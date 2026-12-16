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
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\Regex;

/**
 * Approve, reject, link or unlink: the version the reviewer saw (and, with `subject`, the host record: hidden to
 * unlink, typed to link). CSRF `nowo_document_extract_kit`.
 *
 * @extends AbstractType<mixed>
 */
#[FormKitConfig(FormProfile::NAME)]
final class DecisionType extends AbstractType
{
    use FormOptionsTrait;

    /**
     * Adds the version field.
     *
     * @param array<string, mixed> $options
     */
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $this->withBuilder($builder, function () use ($options): void {
            $this->addTypedField('version', HiddenType::class, ['label' => false, 'placeholder' => false, 'help' => false]);
            if ($options['subject']) {
                $this->addTypedField('subject_type', $options['subject_visible'] ? TextType::class : HiddenType::class, ['label' => 'document_extract.ui.show.subject_type', 'placeholder' => false, 'help' => false, 'constraints' => [new NotBlank(), new Regex('/\A[a-z][a-z0-9_.]{0,63}\z/D')]]);
                $this->addTypedField('subject_id', $options['subject_visible'] ? TextType::class : HiddenType::class, ['label' => 'document_extract.ui.show.subject_id', 'placeholder' => false, 'help' => false, 'constraints' => [new NotBlank(), new Length(max: 128)]]);
            }
        });
    }

    /**
     * Array data, CSRF.
     */
    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class'         => null,
            'csrf_protection'    => true,
            'csrf_token_id'      => FormProfile::CSRF,
            'allow_extra_fields' => false,
            'translation_domain' => FormProfile::DOMAIN,
            'subject'            => false,
            'subject_visible'    => false,
        ]);
        $resolver->setAllowedTypes('subject', 'bool');
        $resolver->setAllowedTypes('subject_visible', 'bool');
    }

    /**
     * Field names `document_extract_decision[...]`.
     */
    public function getBlockPrefix(): string
    {
        return 'document_extract_decision';
    }
}
