<?php

declare(strict_types=1);

namespace App\Form;

use App\Enum\AuthType;
use App\Enum\MailProvider;
use App\Enum\TlsMode;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\EnumType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\PasswordType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * @extends AbstractType<AccountFormData>
 */
final class AccountFormType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $isEdit = (bool) $options['is_edit'];

        $builder
            ->add('name', TextType::class, [
                'label' => 'account.form.name',
                'empty_data' => '',
                'attr' => ['autocomplete' => 'off'],
            ])
            ->add('emailAddress', TextType::class, [
                'label' => 'account.form.email',
                'empty_data' => '',
                'attr' => [
                    'autocomplete' => 'email',
                    'data-provider-preset-target' => 'email',
                    'data-action' => 'input->provider-preset#emailChanged change->provider-preset#emailChanged',
                ],
            ])
            ->add('authType', EnumType::class, [
                'class' => AuthType::class,
                'label' => 'account.form.auth_type',
                'choice_label' => static fn (AuthType $authType): string => 'account.auth_type.'.$authType->value,
                'choice_translation_domain' => 'messages',
                'attr' => [
                    'data-provider-preset-target' => 'authType',
                    'data-action' => 'change->provider-preset#authTypeChanged',
                ],
            ])
            ->add('provider', EnumType::class, [
                'class' => MailProvider::class,
                'label' => 'account.form.provider',
                'choice_label' => static fn (MailProvider $provider): string => 'account.provider.'.$provider->value,
                'choice_translation_domain' => 'messages',
                'attr' => [
                    'data-provider-preset-target' => 'provider',
                    'data-action' => 'change->provider-preset#providerChanged',
                ],
            ])
            ->add('imapHost', TextType::class, [
                'label' => 'account.form.imap_host',
                'empty_data' => '',
                'attr' => ['autocomplete' => 'off', 'spellcheck' => 'false'],
            ])
            ->add('imapPort', IntegerType::class, [
                'label' => 'account.form.imap_port',
                'attr' => ['min' => 1, 'max' => 65535, 'inputmode' => 'numeric'],
            ])
            ->add('imapTlsMode', EnumType::class, [
                'class' => TlsMode::class,
                'label' => 'account.form.imap_tls',
                'choice_label' => static fn (TlsMode $mode): string => 'account.tls.'.$mode->value,
                'choice_translation_domain' => 'messages',
            ])
            ->add('smtpHost', TextType::class, [
                'label' => 'account.form.smtp_host',
                'empty_data' => '',
                'attr' => ['autocomplete' => 'off', 'spellcheck' => 'false'],
            ])
            ->add('smtpPort', IntegerType::class, [
                'label' => 'account.form.smtp_port',
                'attr' => ['min' => 1, 'max' => 65535, 'inputmode' => 'numeric'],
            ])
            ->add('smtpTlsMode', EnumType::class, [
                'class' => TlsMode::class,
                'label' => 'account.form.smtp_tls',
                'choice_label' => static fn (TlsMode $mode): string => 'account.tls.'.$mode->value,
                'choice_translation_domain' => 'messages',
            ]);

        if ($isEdit) {
            $builder->add('keepCredentials', CheckboxType::class, [
                'label' => 'account.form.keep_credentials',
                'help' => 'account.form.keep_credentials_help',
                'required' => false,
            ]);
        }

        $builder->add('password', PasswordType::class, [
            'label' => $isEdit ? 'account.form.password_edit' : 'account.form.password',
            'help' => $isEdit ? 'account.form.password_help_edit' : 'account.form.password_help',
            // Validation happens server-side; the HTML required attribute would
            // block OAuth2 submissions where the password block is hidden.
            'required' => false,
            'always_empty' => true,
            'empty_data' => '',
            'attr' => ['autocomplete' => 'new-password'],
        ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => AccountFormData::class,
            'is_edit' => false,
        ]);
        $resolver->setAllowedTypes('is_edit', 'bool');
    }
}
