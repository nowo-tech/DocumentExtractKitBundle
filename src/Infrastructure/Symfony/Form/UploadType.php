<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Form;

use Nowo\FormKitBundle\Attribute\FormKitConfig;
use Nowo\FormKitBundle\Form\FormOptionsTrait;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\FileType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\Choice;
use Symfony\Component\Validator\Constraints\File;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotNull;
use Symfony\Component\Validator\Constraints\Regex;

use function array_combine;
use function array_map;
use function is_int;

/**
 * The upload of a document: its type, the file (size bounded here and again at intake, type sniffed at intake) and an
 * optional subject the host passes in the page URL (hidden fields, checked again by the domain). CSRF
 * `nowo_document_extract_kit`.
 *
 * @extends AbstractType<mixed>
 */
#[FormKitConfig(FormProfile::NAME)]
final class UploadType extends AbstractType
{
    use FormOptionsTrait;

    /**
     * Adds the fields.
     *
     * @param array<string, mixed> $options
     */
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        /** @var list<string> $types */
        $types    = $options['document_types'];
        $maxBytes = is_int($options['max_bytes']) && $options['max_bytes'] > 0 ? $options['max_bytes'] : 20971520;
        $this->withBuilder($builder, function () use ($types, $maxBytes): void {
            $this->addTypedField('document_type', ChoiceType::class, [
                'label'       => 'document_extract.ui.upload.type',
                'choices'     => array_combine(array_map(static fn (string $t): string => 'document_extract.type.' . $t, $types), $types),
                'placeholder' => false,
                'help'        => false,
                'constraints' => [new NotNull(), new Choice(choices: $types)],
            ]);
            $this->addTypedField('file', FileType::class, [
                'label'       => 'document_extract.ui.upload.file',
                'help'        => 'document_extract.ui.upload.file_help',
                'placeholder' => false,
                'attr'        => ['accept' => '.pdf,.jpg,.jpeg,.png,.webp,.gif,.tif,.tiff,.txt,.n43,.aeb,.csv,.xml,.ofx,application/pdf,image/*,text/plain,text/csv,application/xml'],
                'constraints' => [new NotNull(), new File(maxSize: $maxBytes)],
            ]);
            $this->addTypedField('subject_type', HiddenType::class, ['required' => false, 'label' => false, 'placeholder' => false, 'help' => false, 'constraints' => [new Regex('/\A[a-z][a-z0-9_.]{0,63}\z/D')]]);
            $this->addTypedField('subject_id', HiddenType::class, ['required' => false, 'label' => false, 'placeholder' => false, 'help' => false, 'constraints' => [new Length(max: 128)]]);
            // A fresh key per rendered form: a double submit or a retried request returns the same extraction.
            $this->addTypedField('idempotency_key', HiddenType::class, ['required' => false, 'label' => false, 'placeholder' => false, 'help' => false, 'constraints' => [new Regex('/\A[A-Za-z0-9._:-]{1,64}\z/D')]]);
        });
    }

    /**
     * Array data, CSRF, options `document_types` and `max_bytes`.
     */
    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class'         => null,
            'csrf_protection'    => true,
            'csrf_token_id'      => FormProfile::CSRF,
            'allow_extra_fields' => false,
            'translation_domain' => FormProfile::DOMAIN,
            'document_types'     => [],
            'max_bytes'          => 20971520,
        ]);
        $resolver->setAllowedTypes('document_types', 'string[]');
        $resolver->setAllowedTypes('max_bytes', 'int');
    }

    /**
     * Field names `document_extract_upload[...]`.
     */
    public function getBlockPrefix(): string
    {
        return 'document_extract_upload';
    }
}
