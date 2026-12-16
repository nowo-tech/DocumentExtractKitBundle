<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Form;

use Nowo\FormKitBundle\Attribute\FormKitConfig;
use Nowo\FormKitBundle\Form\FormOptionsTrait;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\Length;

use function str_replace;

/**
 * Corrections of the scalar fields of an extraction (one text field per editable path, `.` written `__` in the field
 * name) plus the version the reviewer saw. Values are checked again by the document type. CSRF
 * `nowo_document_extract_kit`.
 *
 * @extends AbstractType<mixed>
 */
#[FormKitConfig(FormProfile::NAME)]
final class ReviewType extends AbstractType
{
    use FormOptionsTrait;

    /**
     * Adds a field per path.
     *
     * @param array<string, mixed> $options
     */
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        /** @var list<string> $fields */
        $fields = $options['fields'];
        /** @var string $type */
        $type = $options['document_type'];
        $this->withBuilder($builder, function () use ($fields, $type): void {
            $this->addTypedField('version', HiddenType::class, ['label' => false, 'placeholder' => false, 'help' => false]);
            foreach ($fields as $path) {
                $this->addTypedField(self::fieldName($path), TextType::class, [
                    'label'       => 'document_extract.field.' . $type . '.' . $path,
                    'required'    => false,
                    'placeholder' => false,
                    'help'        => false,
                    'constraints' => [new Length(max: 500)],
                ]);
            }
        });
    }

    /**
     * Array data, CSRF, options `fields` and `document_type`.
     */
    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class'         => null,
            'csrf_protection'    => true,
            'csrf_token_id'      => FormProfile::CSRF,
            'allow_extra_fields' => false,
            'translation_domain' => FormProfile::DOMAIN,
            'fields'             => [],
            'document_type'      => '',
        ]);
        $resolver->setAllowedTypes('fields', 'string[]');
        $resolver->setAllowedTypes('document_type', 'string');
    }

    /**
     * Field names `document_extract_review[...]`.
     */
    public function getBlockPrefix(): string
    {
        return 'document_extract_review';
    }

    /**
     * The form field name of a path.
     */
    public static function fieldName(string $path): string
    {
        return str_replace('.', '__', $path);
    }
}
