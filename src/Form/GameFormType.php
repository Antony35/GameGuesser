<?php

declare(strict_types=1);

namespace App\Form;

use App\Entity\Game;
use App\Entity\Genre;
use App\Entity\Platform;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\FileType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\String\Slugger\SluggerInterface;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Creating and editing a game from the admin panel.
 *
 * Bound to the entity itself, unlike RegistrationFormType: the reason that one
 * needed a DTO was the plain password, which must never be assignable to User.
 * No field here is dangerous to hold, and the only unmapped one is the upload —
 * so the entity is edited directly, and UniqueEntity applies where the unique
 * index is.
 */
final class GameFormType extends AbstractType
{
    public function __construct(
        private readonly SluggerInterface $slugger,
    ) {
    }

    #[\Override]
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('title', TextType::class, [
                'label' => 'Titre',
                'help' => "Le titre que le joueur doit deviner. L'identifiant technique en est dérivé à la création et ne bouge plus ensuite.",
                'attr' => ['autofocus' => true, 'maxlength' => 255],
            ])
            ->add('releaseYear', IntegerType::class, [
                'label' => 'Année de sortie',
                'required' => false,
                'help' => 'Facultative : elle ne sert qu’au récapitulatif de fin de manche.',
            ])
            // by_reference: false is what makes these two work at all. Left to
            // its default, the mapper hands the submitted array straight to
            // PropertyAccess, which tries to assign Game::$genres — a
            // `private(set)` property, so the request dies with "Cannot modify
            // private(set) property". Turned off, PropertyAccess looks for the
            // addGenre()/removeGenre() pair instead and applies the difference
            // through it, which is also how Doctrine is told what actually
            // changed rather than being handed a brand new collection.
            ->add('genres', EntityType::class, [
                'class' => Genre::class,
                'choice_label' => 'name',
                'label' => 'Genres',
                'multiple' => true,
                'expanded' => true,
                'required' => false,
                'by_reference' => false,
            ])
            ->add('platforms', EntityType::class, [
                'class' => Platform::class,
                'choice_label' => 'name',
                'label' => 'Plateformes',
                'multiple' => true,
                'expanded' => true,
                'required' => false,
                'by_reference' => false,
            ])
            // Unmapped: Game::$localImage holds a file name, not an upload. The
            // controller hands the file to GameCoverManager, which decides where
            // it lands and under which name.
            ->add('cover', FileType::class, [
                'label' => 'Jaquette',
                'mapped' => false,
                'required' => false,
                'help' => 'JPEG, PNG ou WebP, 2 Mo maximum. Un jeu sans jaquette n’est jamais tiré au sort.',
                // Constraints on the field itself, unlike RegistrationFormType:
                // that rule holds for mapped fields, whose object can carry them.
                // An unmapped field has no object, so the form is the only place
                // left. `extensions` checks the real MIME type too, not just the
                // name the browser sent.
                'constraints' => [
                    new Assert\File(
                        maxSize: '2M',
                        extensions: ['jpg', 'jpeg', 'png', 'webp'],
                        extensionsMessage: 'Formats acceptés : JPEG, PNG ou WebP.',
                    ),
                ],
            ]);
    }

    #[\Override]
    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => Game::class,
            // The Form component instantiates data_class without arguments,
            // which Game refuses: it demands a title and a slug. empty_data is
            // the documented way out — the object is built from what was
            // submitted, and the slug is derived once, at creation. Editing
            // never comes through here, so renaming a game leaves its slug and
            // its cover file untouched.
            'empty_data' => function (FormInterface $form): Game {
                $title = (string) $form->get('title')->getData();

                return new Game($title, $this->slugger->slug($title)->lower()->toString());
            },
            // The slug is not a field of this form, so a UniqueEntity violation
            // on it would surface at the top of the form, detached from anything
            // the admin typed. Mapped back onto the title, which is what
            // produced it.
            'error_mapping' => ['slug' => 'title'],
        ]);
    }
}
