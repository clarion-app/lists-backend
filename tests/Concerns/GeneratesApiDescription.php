<?php

namespace Tests\Concerns;

use ClarionApp\Backend\ApiManager;
use ClarionApp\Backend\ClarionPackageServiceProvider;
use ClarionApp\Backend\Services\DocumentationService;
use ClarionApp\ListsBackend\ListsBackendServiceProvider;
use Dedoc\Scramble\Infer\Reflector\ClassReflector;
use Dedoc\Scramble\Infer\Reflector\MethodReflector;
use Dedoc\Scramble\ScrambleServiceProvider;
use ReflectionClass;

/**
 * Generates the node's real API description inside the test application:
 * the package's provider and Scramble are loaded, and the description comes
 * from the production entry point (DocumentationService) and the production
 * offering rule (ApiManager::getOperations()).
 *
 * Every application build first empties the process-wide statics the backend
 * keeps (ApiManager's description cache and the package registries of
 * ClarionPackageServiceProvider) and Scramble's reflector caches (a method
 * body parsed for an earlier test's description is not read again for its
 * validation rules' doc comments), so nothing leaks in from another test.
 * That is process hygiene; no production behaviour is replaced.
 *
 * Use it from a class extending Tests\TestCase.
 */
trait GeneratesApiDescription
{
    /** The package's path prefix in the generated description (no "api" prefix). */
    public const PACKAGE_PATH = '/clarion-app/lists';

    /** The package name the assistant's offering is asked for. */
    public const PACKAGE_NAME = '@clarion-app/lists';

    protected function getPackageProviders($app): array
    {
        $this->resetBackendStatics();

        return [ListsBackendServiceProvider::class, ScrambleServiceProvider::class];
    }

    private function resetBackendStatics(): void
    {
        $targets = [
            [ApiManager::class, 'apiDocsCache', null],
            [ClarionPackageServiceProvider::class, 'packageOperations', []],
            [ClarionPackageServiceProvider::class, 'packageDescriptions', []],
            [ClarionPackageServiceProvider::class, 'customPrompts', []],
            [ClassReflector::class, 'cache', []],
            [MethodReflector::class, 'cache', []],
        ];

        foreach ($targets as [$class, $property, $empty]) {
            $reflection = new ReflectionClass($class);
            $reflection->getProperty($property)->setValue(null, $empty);
        }
    }

    /** The whole generated description, through the production entry point. */
    protected function description(): array
    {
        return (new DocumentationService())->getApiDocs();
    }

    /**
     * Every operation of the package in the description.
     *
     * @return list<array{method: string, path: string, operationId: ?string, summary: ?string, description: ?string}>
     */
    protected function listsOperations(?array $description = null): array
    {
        $description ??= $this->description();
        $operations = [];

        foreach ($description['paths'] ?? [] as $path => $methods) {
            if ($path !== self::PACKAGE_PATH && !str_starts_with($path, self::PACKAGE_PATH.'/')) {
                continue;
            }
            foreach ($methods as $method => $details) {
                if (!is_array($details)) {
                    continue;
                }
                $operations[] = [
                    'method'      => strtoupper($method),
                    'path'        => $path,
                    'operationId' => $details['operationId'] ?? null,
                    'summary'     => $details['summary'] ?? null,
                    'description' => $details['description'] ?? null,
                ];
            }
        }

        return $operations;
    }

    /** What the assistant is offered of this package (ApiManager::getOperations with the package filter). */
    protected function offeredForPackage(): array
    {
        return ApiManager::getOperations(self::PACKAGE_NAME);
    }
}
