<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Form;

use Nowo\FormKitBundle\Attribute\FormKitConfig;
use Nowo\FormKitBundle\Form\FormOptionsTrait;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Approve or reject: the version the reviewer saw. CSRF `nowo_document_extract_kit`.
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
        $this->withBuilder($builder, function (): void {
            $this->addTypedField('version', HiddenType::class, ['label' => false, 'placeholder' => false, 'help' => false]);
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
        ]);
    }

    /**
     * Field names `document_extract_decision[...]`.
     */
    public function getBlockPrefix(): string
    {
        return 'document_extract_decision';
    }
}
