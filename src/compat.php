<?php

declare(strict_types=1);

/**
 * Lazy backward-compatibility autoloader mapping legacy `GrowWithAI\WebsiteConnector\*`
 * classes and interfaces to their canonical `GrowAImaster\WebsiteConnector\*` equivalents.
 */
spl_autoload_register(static function (string $class): void {
    $legacyPrefix = 'GrowWithAI\\WebsiteConnector\\';
    if (!str_starts_with($class, $legacyPrefix)) {
        return;
    }

    $explicitMap = [
        'GrowWithAI\\WebsiteConnector\\GrowWithAiConnector' =>
            'GrowAImaster\\WebsiteConnector\\GrowAImasterConnector',
        'GrowWithAI\\WebsiteConnector\\Laravel\\GrowWithAiConnectorServiceProvider' =>
            'GrowAImaster\\WebsiteConnector\\Laravel\\GrowAImasterConnectorServiceProvider',
        'GrowWithAI\\WebsiteConnector\\Laravel\\GrowWithAiConnectorController' =>
            'GrowAImaster\\WebsiteConnector\\Laravel\\GrowAImasterConnectorController',
        'GrowWithAI\\WebsiteConnector\\Laravel\\GrowWithAiConnectorMiddleware' =>
            'GrowAImaster\\WebsiteConnector\\Laravel\\GrowAImasterConnectorMiddleware',
        'GrowWithAI\\WebsiteConnector\\Symfony\\GrowWithAiSymfonyController' =>
            'GrowAImaster\\WebsiteConnector\\Symfony\\GrowAImasterSymfonyController',
        'GrowWithAI\\WebsiteConnector\\Symfony\\GrowWithAiConnectorBundle' =>
            'GrowAImaster\\WebsiteConnector\\Symfony\\GrowAImasterConnectorBundle',
    ];

    $target = $explicitMap[$class]
        ?? ('GrowAImaster\\WebsiteConnector\\' . substr($class, strlen($legacyPrefix)));

    if (
        (class_exists($target, true) || interface_exists($target, true) || trait_exists($target, true))
        && !class_exists($class, false)
        && !interface_exists($class, false)
        && !trait_exists($class, false)
    ) {
        @class_alias($target, $class);
    }
});
