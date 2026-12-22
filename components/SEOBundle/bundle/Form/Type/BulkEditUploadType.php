<?php

/**
 * NovaeZSEOBundle BulkEditUploadType.
 *
 * @package   Novactive\Bundle\eZSEOBundle
 *
 * @author    Novactive <s.morel@novactive.com>
 * @copyright 2015 Novactive
 * @license   https://github.com/Novactive/NovaeZSEOBundle/blob/master/LICENSE MIT Licence
 */

declare(strict_types=1);

namespace Novactive\Bundle\eZSEOBundle\Form\Type;

use Novactive\Bundle\eZSEOBundle\Core\BulkEdit\BulkEditSettings;
use Novactive\Bundle\eZSEOBundle\Core\BulkEdit\RowReason;
use Novactive\Bundle\eZSEOBundle\Core\BulkEdit\Spreadsheet\InvalidRequestFileException;
use Novactive\Bundle\eZSEOBundle\Core\Helper\SpreadsheetHelper;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\FileType;
use Symfony\Component\Form\Extension\Core\Type\SubmitType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\Callback;
use Symfony\Component\Validator\Constraints\File;
use Symfony\Component\Validator\Constraints\NotNull;
use Symfony\Component\Validator\Context\ExecutionContextInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

class BulkEditUploadType extends AbstractType
{
    public function __construct(
        private BulkEditSettings $settings,
        private TranslatorInterface $translator
    ) {
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $notReadable = $this->translator->trans(
            InvalidRequestFileException::NOT_READABLE_XLSX,
            [],
            RowReason::TRANSLATION_DOMAIN
        );
        $tooLarge = $this->translator->trans('bulk_edit.error.file_too_large', [], RowReason::TRANSLATION_DOMAIN);

        $builder
            ->add(
                'file',
                FileType::class,
                [
                    'required' => true,
                    'label' => 'bulk_edit.upload.label.file',
                    'help' => 'bulk_edit.upload.help',
                    'constraints' => [
                        new NotNull(['message' => $notReadable]),
                        new File(
                            [
                                'maxSize' => $this->settings->getMaxFileSize(),
                                'maxSizeMessage' => $tooLarge,
                                'mimeTypes' => [
                                    SpreadsheetHelper::CONTENT_TYPE,
                                    'application/zip',
                                    'application/x-zip-compressed',
                                ],
                                'mimeTypesMessage' => $notReadable,
                            ]
                        ),
                        new Callback(
                            static function ($file, ExecutionContextInterface $context) use ($notReadable): void {
                                if (!$file instanceof UploadedFile) {
                                    return;
                                }
                                $extension = pathinfo($file->getClientOriginalName(), PATHINFO_EXTENSION);
                                if ('xlsx' !== strtolower($extension)) {
                                    $context->buildViolation($notReadable)->addViolation();
                                }
                            }
                        ),
                    ],
                ]
            )
            ->add(
                'submit',
                SubmitType::class,
                [
                    'label' => 'bulk_edit.upload.submit',
                    'attr' => ['class' => 'ibexa-btn ibexa-btn--primary'],
                ]
            );
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['translation_domain' => RowReason::TRANSLATION_DOMAIN]);
    }

    public function getBlockPrefix(): string
    {
        return 'novaseo_bulk_edit_upload';
    }
}
