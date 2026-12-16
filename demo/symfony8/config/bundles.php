<?php

declare(strict_types=1);

return [
    Symfony\Bundle\FrameworkBundle\FrameworkBundle::class          => ['all' => true],
    Doctrine\Bundle\DoctrineBundle\DoctrineBundle::class            => ['all' => true],
    Symfony\Bundle\SecurityBundle\SecurityBundle::class            => ['all' => true],
    Symfony\Bundle\TwigBundle\TwigBundle::class                    => ['all' => true],
    Twig\Extra\TwigExtraBundle\TwigExtraBundle::class              => ['all' => true],
    Symfony\Bundle\DebugBundle\DebugBundle::class                  => ['dev' => true],
    Symfony\Bundle\WebProfilerBundle\WebProfilerBundle::class      => ['dev' => true, 'test' => true],
    Nowo\HotReloadBundle\NowoHotReloadBundle::class                => ['dev' => true, 'test' => true],
    Nowo\TwigInspectorBundle\NowoTwigInspectorBundle::class        => ['dev' => true, 'test' => true],
    Nowo\UiKitBundle\NowoUiKitBundle::class                        => ['all' => true],
    Nowo\FormKitBundle\NowoFormKitBundle::class                    => ['all' => true],
    Nowo\DocumentExtractKitBundle\NowoDocumentExtractKitBundle::class                    => ['all' => true],
];
