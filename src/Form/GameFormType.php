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
 * Bound to the entity, unlike RegistrationFormType: nothing here is dangerous to
 * hold, so UniqueEntity applies where the unique index is.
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
            // its default, the mapper assigns Game::$genres directly and the
            // request dies on a `private(set)` property. Turned off,
            // PropertyAccess uses the addGenre()/removeGenre() pair instead.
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
            // Unmapped: Game::$localImage holds a file name, not an upload.
            ->add('cover', FileType::class, [
                'label' => 'Jaquette',
                'mapped' => false,
                'required' => false,
                'help' => 'JPEG, PNG ou WebP, 2 Mo maximum. Un jeu sans jaquette n’est jamais tiré au sort.',
                // On the field and not on an object, which an unmapped field has
                // none of. `extensions` checks the real MIME type, not the name.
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
            // The Form component instantiates data_class with no arguments, which
            // Game refuses. Editing never comes through here, so the slug — and
            // the cover file named after it — is derived once and never again.
            'empty_data' => function (FormInterface $form): Game {
                $title = (string) $form->get('title')->getData();

                return new Game($title, $this->slugger->slug($title)->lower()->toString());
            },
            // The slug is not a field here, so its violation would surface at the
            // top of the form, detached from anything the admin typed.
            'error_mapping' => ['slug' => 'title'],
        ]);
    }
}
