<?php

declare(strict_types=1);

namespace App\Form;

use App\Dto\RawgImportInput;
use App\Dto\RawgReference;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * The web face of app:import-games.
 *
 * Bound to RawgImportInput, the same object the command builds, so the two entry
 * points cannot drift apart on what an import request is.
 *
 * The two reference lists arrive as options rather than being fetched here. A
 * FormType that called an HTTP API while being built would make every render of
 * this page depend on RAWG being up, with no way for the controller to say so —
 * the controller fetches them, catches the failure, and decides what to show.
 */
final class RawgImportType extends AbstractType
{
    #[\Override]
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        /** @var list<RawgReference> $genres */
        $genres = $options['genres'];
        /** @var list<RawgReference> $platforms */
        $platforms = $options['platforms'];

        $builder
            ->add('limit', IntegerType::class, [
                'label' => 'Nombre de jeux',
                'help' => \sprintf(
                    'Jeux à examiner chez RAWG, %d au maximum depuis le panel. Les jeux déjà connus comptent dedans.',
                    RawgImportInput::WEB_MAX_LIMIT,
                ),
                // The real ceiling is the Assert on the DTO; these only spare a
                // round trip. A hand-made POST still meets the constraint.
                'attr' => ['min' => 1, 'max' => RawgImportInput::WEB_MAX_LIMIT, 'autofocus' => true],
            ])
            ->add('genre', ChoiceType::class, [
                'label' => 'Genre',
                'required' => false,
                'placeholder' => 'Tous les genres',
                'choices' => self::asChoices($genres),
                'help' => 'Facultatif : sans filtre, RAWG renvoie les jeux les plus populaires.',
            ])
            ->add('platform', ChoiceType::class, [
                'label' => 'Plateforme',
                'required' => false,
                'placeholder' => 'Toutes les plateformes',
                'choices' => self::asChoices($platforms),
            ]);
    }

    #[\Override]
    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => RawgImportInput::class,
            // The `web` group is what activates the per-import ceiling. The
            // console validates Default alone and may ask for more.
            'validation_groups' => ['Default', 'web'],
            'genres' => [],
            'platforms' => [],
        ]);

        $resolver->setAllowedTypes('genres', 'array');
        $resolver->setAllowedTypes('platforms', 'array');
    }

    /**
     * ChoiceType reads [label => value], which is the reverse of how a reference
     * list reads.
     *
     * @param list<RawgReference> $references
     *
     * @return array<string, string>
     */
    private static function asChoices(array $references): array
    {
        return array_combine(
            array_map(static fn (RawgReference $reference): string => $reference->name, $references),
            array_map(static fn (RawgReference $reference): string => $reference->slug, $references),
        );
    }
}
