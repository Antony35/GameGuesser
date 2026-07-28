<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Game;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * What batch 4 has to prove: an account can be created and used, /profile is
 * private, and a session owned by a player is out of reach of every other one.
 *
 * That last test is the account-level counterpart of the guest IDOR already
 * covered by PlayControllerTest. Both branches of GameSessionVoter are now
 * checked rather than assumed.
 *
 * Same transaction-and-rollback isolation as PlayControllerTest.
 */
#[CoversClass(\App\Controller\RegistrationController::class)]
#[CoversClass(\App\Controller\SecurityController::class)]
#[CoversClass(\App\Controller\ProfileController::class)]
#[CoversClass(\App\Command\CreateAdminCommand::class)]
#[CoversClass(\App\Security\Voter\GameSessionVoter::class)]
final class AuthenticationTest extends WebTestCase
{
    private const string PASSWORD = 'un-mot-de-passe';

    private KernelBrowser $client;
    private EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();

        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->entityManager->getConnection()->beginTransaction();

        $this->seedCatalogue();
    }

    protected function tearDown(): void
    {
        $connection = $this->entityManager->getConnection();

        if ($connection->isTransactionActive()) {
            $connection->rollBack();
        }

        parent::tearDown();
    }

    public function testRegisteringCreatesAnAccountAndLogsThePlayerIn(): void
    {
        $crawler = $this->client->request('GET', '/register');
        self::assertResponseIsSuccessful();

        $form = $crawler->selectButton('Créer mon compte')->form([
            'registration_form[email]' => 'nouveau@example.test',
            'registration_form[nickname]' => 'Nouveau',
            'registration_form[plainPassword][first]' => self::PASSWORD,
            'registration_form[plainPassword][second]' => self::PASSWORD,
        ]);
        $this->client->submit($form);

        self::assertResponseRedirects('/');

        $user = $this->entityManager->getRepository(User::class)->findOneBy(['email' => 'nouveau@example.test']);
        self::assertInstanceOf(User::class, $user);
        self::assertNotSame(self::PASSWORD, $user->password, 'The password reached the database in clear.');
        self::assertSame(['ROLE_USER'], $user->getRoles());

        // Logged in straight away: /profile is reachable without a login form.
        $this->client->request('GET', '/profile');
        self::assertResponseIsSuccessful();
    }

    /** The two passwords of the RepeatedType must match before anything is created. */
    public function testRegistrationRefusesMismatchedPasswords(): void
    {
        $crawler = $this->client->request('GET', '/register');

        $this->client->submit($crawler->selectButton('Créer mon compte')->form([
            'registration_form[email]' => 'rate@example.test',
            'registration_form[nickname]' => 'Rate',
            'registration_form[plainPassword][first]' => self::PASSWORD,
            'registration_form[plainPassword][second]' => 'autre-chose',
        ]));

        // 422 and not 200: render() detects the invalid submitted form and sets
        // the status itself, which is what makes Turbo replace the form rather
        // than treat the response as a successful navigation.
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSelectorTextContains('.auth__form', 'Les deux mots de passe ne correspondent pas.');
        self::assertNull($this->entityManager->getRepository(User::class)->findOneBy(['email' => 'rate@example.test']));
    }

    /**
     * UniqueEntity carries entityClass because RegistrationInput is not an
     * entity. Worth a test: get that option wrong and the constraint silently
     * checks nothing, leaving the unique index to answer with a 500.
     */
    public function testRegistrationRefusesAnEmailOrNicknameAlreadyTaken(): void
    {
        $this->createUser('pris@example.test', 'Pris');

        foreach ([
            'e-mail' => ['pris@example.test', 'AutrePseudo'],
            'pseudo' => ['autre@example.test', 'Pris'],
        ] as $field => [$email, $nickname]) {
            $crawler = $this->client->request('GET', '/register');
            $this->client->submit($crawler->selectButton('Créer mon compte')->form([
                'registration_form[email]' => $email,
                'registration_form[nickname]' => $nickname,
                'registration_form[plainPassword][first]' => self::PASSWORD,
                'registration_form[plainPassword][second]' => self::PASSWORD,
            ]));

            self::assertResponseStatusCodeSame(
                Response::HTTP_UNPROCESSABLE_ENTITY,
                \sprintf('A duplicate %s went through.', $field),
            );
        }

        self::assertCount(1, $this->entityManager->getRepository(User::class)->findAll());
    }

    /** The console must not be able to create an account the web would refuse. */
    public function testCreateAdminRefusesATooShortPassword(): void
    {
        $tester = new CommandTester(
            (new Application(self::$kernel))->find('app:create-admin'),
        );

        $exitCode = $tester->execute([
            'email' => 'admin@example.test',
            'nickname' => 'Chef',
            '--password' => 'court',
        ]);

        self::assertSame(Command::INVALID, $exitCode);
        self::assertNull($this->entityManager->getRepository(User::class)->findOneBy(['email' => 'admin@example.test']));
    }

    public function testLoggingInWithTheRightPassword(): void
    {
        $this->createUser('joueur@example.test', 'Joueur');

        $crawler = $this->client->request('GET', '/login');
        $this->client->submit($crawler->selectButton('Se connecter')->form([
            'email' => 'joueur@example.test',
            'password' => self::PASSWORD,
        ]));

        self::assertResponseRedirects('/');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.site-nav__links', 'Joueur');
    }

    public function testLoggingInWithAWrongPasswordSaysNothingUseful(): void
    {
        $this->createUser('joueur@example.test', 'Joueur');

        $crawler = $this->client->request('GET', '/login');
        $this->client->submit($crawler->selectButton('Se connecter')->form([
            'email' => 'joueur@example.test',
            'password' => 'pas-le-bon',
        ]));

        $this->client->followRedirect();

        // One generic message: naming the wrong field would confirm the other.
        self::assertSelectorTextContains('.auth__error', 'Adresse e-mail ou mot de passe incorrect.');
    }

    /** Unlike the game routes, a 401 is the right answer here: log in and come back. */
    public function testProfileIsUnreachableWithoutAnAccount(): void
    {
        $this->client->request('GET', '/profile');

        self::assertResponseRedirects('http://localhost/login');
    }

    /**
     * The account branch of GameSessionVoter.
     *
     * A session created while logged in carries no sessionId, so nothing but the
     * user identity can open it — not even the HTTP session it was born under.
     */
    public function testASessionOfAPlayerIsUnreachableToAnotherPlayer(): void
    {
        $owner = $this->createUser('proprietaire@example.test', 'Proprietaire');
        $intruder = $this->createUser('intrus@example.test', 'Intrus');

        $this->client->loginUser($owner);
        $url = '/play/'.$this->startSession().'/round/1';
        self::assertResponseIsSuccessful();

        $this->client->loginUser($intruder);
        $this->client->request('GET', $url);

        self::assertSame(Response::HTTP_FORBIDDEN, $this->client->getResponse()->getStatusCode());
    }

    /** A logged in player's session is listed in their history; a guest's is not. */
    public function testTheHistoryOnlyShowsTheSessionsOfTheAccount(): void
    {
        // One guest session first, under the very same browser.
        $this->startSession();

        $player = $this->createUser('joueur@example.test', 'Joueur');
        $this->client->loginUser($player);
        $this->startSession();

        $crawler = $this->client->request('GET', '/profile');

        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('.history__item'), 'The guest session leaked into the history.');
    }

    private function createUser(string $email, string $nickname): User
    {
        $user = new User($email, $nickname);
        $user->changePassword(
            self::getContainer()->get(UserPasswordHasherInterface::class)->hashPassword($user, self::PASSWORD),
        );

        $this->entityManager->persist($user);
        $this->entityManager->flush();

        return $user;
    }

    /** Starts a game the way the home page does, and returns the session id. */
    private function startSession(): int
    {
        $crawler = $this->client->request('GET', '/');
        $this->client->submit($crawler->selectButton('Jouer')->form());

        self::assertResponseRedirects();
        $location = (string) $this->client->getResponse()->headers->get('Location');
        self::assertSame(1, preg_match('#/play/(\d+)/round/1#', $location, $matches));

        $this->client->request('GET', $location);

        return (int) $matches[1];
    }

    private function seedCatalogue(): void
    {
        foreach (['Hades', 'Celeste', 'Stardew Valley', 'Hollow Knight', 'Disco Elysium'] as $index => $title) {
            $slug = 'test-game-'.$index;
            $game = new Game($title, $slug);
            $game->localImage = $slug.'.jpg';

            $this->entityManager->persist($game);
        }

        $this->entityManager->flush();
    }
}
