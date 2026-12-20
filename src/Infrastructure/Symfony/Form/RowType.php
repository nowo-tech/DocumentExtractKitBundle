<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Form;

use Nowo\FormKitBundle\Attribute\FormKitConfig;
use Nowo\FormKitBundle\Form\FormOptionsTrait;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\Range;

/**
 * One row of a list of an extraction (an invoice line, a tax, a statement movement), added or edited in the deferred
 * row dialog: one text field per row field (`field_<name>`), the 1-based position in the list (optional: empty keeps the row where it
 * is, or adds it at the end) and the version the reviewer saw. Values are checked again by the document type. CSRF
 * `nowo_document_extract_kit`.
 *
 * @extends AbstractType<mixed>
 */
#[FormKitConfig(FormProfile::NAME)]
final class RowType extends AbstractType
{
    use FormOptionsTrait;

    /**
     * Adds a field per row field, the position and the version.
     *
     * @param array<string, mixed> $options
     */
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        /** @var list<string> $fields */
        $fields = $options['fields'];
        /** @var string $prefix */
        $prefix = $options['label_prefix'];
        /** @var int $positions */
        $positions = $options['positions'];
        $this->withBuilder($builder, function () use ($fields, $prefix, $positions): void {
            $this->addTypedField('version', HiddenType::class, ['label' => false, 'placeholder' => false, 'help' => false]);
            foreach ($fields as $field) {
                $this->addTypedField(self::fieldName($field), TextType::class, [
                    'label'       => $prefix . $field,
                    'required'    => false,
                    'placeholder' => false,
                    'help'        => false,
                    'constraints' => [new Length(max: 500)],
                ]);
            }
            $this->addTypedField('position', IntegerType::class, [
                'label'       => 'document_extract.ui.rows.position',
                'help'        => 'document_extract.ui.rows.position_help',
                'required'    => false,
                'placeholder' => false,
                'attr'        => ['min' => 1, 'max' => $positions],
                'constraints' => [new Range(min: 1, max: $positions)],
            ]);
        });
    }

    /**
     * Array data, CSRF, options `fields`, `label_prefix` and `positions` (the highest position allowed).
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
            'label_prefix'       => '',
            'positions'          => 1,
        ]);
        $resolver->setAllowedTypes('fields', 'string[]');
        $resolver->setAllowedTypes('label_prefix', 'string');
        $resolver->setAllowedTypes('positions', 'int');
    }

    /**
     * Field names `document_extract_row[...]`.
     */
    public function getBlockPrefix(): string
    {
        return 'document_extract_row';
    }

    /**
     * The form field name of a row field (`field_amount`: never clashes with `version` or `position`).
     */
    public static function fieldName(string $field): string
    {
        return 'field_' . $field;
    }
}
