<?php

declare(strict_types=1);

namespace App\Form;

use App\Entity\Account;
use App\Repository\AccountRepository;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\FileType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * @extends AbstractType<ComposeFormData>
 */
final class ComposeFormType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('account', EntityType::class, [
                'class' => Account::class,
                'label' => 'compose.form.account',
                'choice_label' => static fn (Account $account): string => \sprintf('%s (%s)', $account->getName(), $account->getEmailAddress()),
                'query_builder' => static fn (AccountRepository $repository) => $repository->createQueryBuilder('a')
                    ->orderBy('a.name', 'ASC')
                    ->addOrderBy('a.id', 'ASC'),
                'required' => true,
            ])
            ->add('to', TextType::class, [
                'label' => 'compose.form.to',
                'help' => 'compose.form.addresses_help',
                'empty_data' => '',
                'attr' => ['autocomplete' => 'off'],
            ])
            ->add('cc', TextType::class, [
                'label' => 'compose.form.cc',
                'required' => false,
                'empty_data' => '',
                'attr' => ['autocomplete' => 'off'],
            ])
            ->add('bcc', TextType::class, [
                'label' => 'compose.form.bcc',
                'required' => false,
                'empty_data' => '',
                'attr' => ['autocomplete' => 'off'],
            ])
            ->add('subject', TextType::class, [
                'label' => 'compose.form.subject',
                'empty_data' => '',
                'attr' => ['autocomplete' => 'off'],
            ])
            ->add('text', TextareaType::class, [
                'label' => 'compose.form.text',
                'empty_data' => '',
                'attr' => ['rows' => 12],
            ])
            ->add('attachments', FileType::class, [
                'label' => 'compose.form.attachments',
                'help' => 'compose.form.attachments_help',
                'required' => false,
                'multiple' => true,
                'attr' => [
                    'data-compose-attachments-target' => 'input',
                    'data-action' => 'change->compose-attachments#update',
                    'class' => 'file:mr-3 file:rounded-md file:border-0 file:bg-sky-700 file:px-3 file:py-2 file:text-sm file:font-semibold file:text-white hover:file:bg-sky-800 dark:file:bg-sky-700 dark:hover:file:bg-sky-600',
                ],
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => ComposeFormData::class,
        ]);
    }

    public function getBlockPrefix(): string
    {
        return 'compose';
    }
}
