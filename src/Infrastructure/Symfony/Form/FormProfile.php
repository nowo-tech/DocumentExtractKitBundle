<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Form;

/**
 * FormKit profile of the bundle's forms (REQ-TWIG-005), prepended by the bundle when the host does not declare it
 * (labels in the `NowoDocumentExtractKitBundle` domain).
 */
final class FormProfile
{
    /** The profile name. */
    public const NAME = 'document_extract_kit';

    /** CSRF token id of every bundle form. */
    public const CSRF = 'nowo_document_extract_kit';

    /** Translation domain of the labels. */
    public const DOMAIN = 'NowoDocumentExtractKitBundle';
}
