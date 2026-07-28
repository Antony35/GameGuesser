<?php

declare(strict_types=1);

namespace App\Form;

use App\Dto\RegistrationInput;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\EmailType;
use Symfony\Component\Form\Extension\Core\Type\PasswordType;
use Symfony\Component\Form\Extension\Core\Type\RepeatedType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * The form is a class and not markup in a template because it carries the shape
 * of the data: field types, labels and constraints live in one place, and the
 * template only renders whatever it is given.
 *
 * No constraints here: they are on RegistrationInput. A rule written in the form
 * only applies to requests coming through that form, while a rule on the object
 * applies wherever the object is built.
 */
final class RegistrationFormType extends AbstractType
{
    #[\Override]
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('email', EmailType::class, [
                'label' => 'Adresse e-mail',
                'attr' => ['autocomplete' => 'email', 'autofocus' => true],
            ])
            ->add('nickname', TextType::class, [
                'label' => 'Pseudo',
                'help' => 'Le nom affiché au classement.',
                'attr' => ['autocomplete' => 'nickname', 'maxlength' => 30],
            ])
            // RepeatedType renders two inputs and only lets the value through
            // when both match, so the mismatch never reaches the validator.
            ->add('plainPassword', RepeatedType::class, [
                'type' => PasswordType::class,
                'invalid_message' => 'Les deux mots de passe ne correspondent pas.',
                'first_options' => [
                    'label' => 'Mot de passe',
                    'attr' => ['autocomplete' => 'new-password'],
                ],
                'second_options' => [
                    'label' => 'Confirmation',
                    'attr' => ['autocomplete' => 'new-password'],
                ],
            ]);
    }

    #[\Override]
    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => RegistrationInput::class,
        ]);
    }
}
