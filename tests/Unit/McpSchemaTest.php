<?php

use Elcreator\aDataForSeo\Mcp\Operations;
use Elcreator\aDataForSeo\Mcp\ToolProvider;
use Elcreator\aDataForSeo\Mcp\Tools\ApplyFixTool;
use Elcreator\aDataForSeo\Mcp\Tools\AuditTool;
use Elcreator\aDataForSeo\Mcp\Tools\CreateDraftTool;
use Elcreator\aDataForSeo\Mcp\Tools\EstimateTool;
use Elcreator\aDataForSeo\Mcp\Tools\MatrixTool;
use Elcreator\aDataForSeo\Mcp\Tools\RankingsTool;
use Elcreator\aDataForSeo\Mcp\Tools\SerpTool;
use Elcreator\aDataForSeo\Mcp\Tools\StartJobTool;
use Elcreator\aDataForSeo\Mcp\Tools\UndoChangeTool;
use Elcreator\aDataForSeo\Models\Job;
use EvolutionCMS\eMCP\Contracts\DestructiveSite;
use EvolutionCMS\eMCP\Contracts\RequiresPermission;
use EvolutionCMS\eMCP\Contracts\SpendsMoney;
use EvolutionCMS\eMCP\Contracts\WritesSite;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

require_once dirname(__DIR__) . '/fixtures/mcp.php';

afterEach(fn () => Mockery::close());

it('advertises every supported argument with its schema type and required flag', function (string $class, array $fields, string $required) {
    $schema = Mockery::mock(JsonSchema::class);
    $properties = [];

    foreach ($fields as $name => $type) {
        $property = Mockery::mock();
        $property->shouldReceive('description')->once()->with(Mockery::type('string'))->andReturnSelf();
        $property->shouldReceive('required')->times($name === $required ? 1 : 0)->andReturnSelf();

        if ($name === 'kind') {
            $property->shouldReceive('enum')->once()->with(Job::KINDS)->andReturnSelf();
        }

        if ($name === 'parent') {
            $property->shouldReceive('min')->once()->with(0)->andReturnSelf();
        }

        $schema->shouldReceive($type)->once()->withNoArgs()->andReturn($property);
        $properties[$name] = $property;
    }

    expect((new $class())->schema($schema))->toBe($properties);
})->with([
    'apply overrides' => [ApplyFixTool::class, ['issue' => 'integer', 'fields' => 'object', 'new_url' => 'string', 'preview' => 'boolean', 'site' => 'string'], 'issue'],
    'estimate options' => [EstimateTool::class, ['kind' => 'string', 'options' => 'object', 'site' => 'string'], 'kind'],
    'draft inputs' => [CreateDraftTool::class, ['target' => 'integer', 'parent' => 'integer', 'pagetitle' => 'string', 'preview' => 'boolean', 'site' => 'string'], 'target'],
    'matrix filters' => [MatrixTool::class, ['country' => 'string', 'lang' => 'string', 'tier' => 'string', 'status' => 'string', 'site' => 'string'], ''],
    'SERP target' => [SerpTool::class, ['target' => 'integer', 'site' => 'string'], 'target'],
    'start options' => [StartJobTool::class, ['kind' => 'string', 'options' => 'object', 'site' => 'string'], 'kind'],
    'undo id' => [UndoChangeTool::class, ['change' => 'integer', 'site' => 'string'], 'change'],
]);

it('advertises the saved reports as read-only with structured results', function (string $class, array $fields) {
    $reflection = new ReflectionClass($class);
    $property = Mockery::mock();
    $property->shouldReceive('description', 'enum', 'items', 'nullable', 'required')->andReturnSelf();
    $schema = Mockery::mock(JsonSchema::class);
    $schema->shouldReceive('object', 'array', 'string', 'integer', 'number')->andReturn($property);

    expect($reflection->getAttributes(IsReadOnly::class))->toHaveCount(1)
        ->and(array_keys((new $class())->outputSchema($schema)))->toBe($fields);
})->with([
    'audit' => [AuditTool::class, ['cards']],
    'matrix' => [MatrixTool::class, ['targets', 'totals']],
    'rankings' => [RankingsTool::class, ['dates', 'rows']],
    'SERP' => [SerpTool::class, ['target']],
]);

it('registers the mutations behind their gates and routes them to service operations', function () {
    $registered = (new ToolProvider())->tools();

    foreach ([ApplyFixTool::class => 'applyFix', CreateDraftTool::class => 'createDraft', StartJobTool::class => 'startJob', UndoChangeTool::class => 'undoChange'] as $class => $operation) {
        expect($registered)->toContain($class)
            ->and(is_subclass_of($class, WritesSite::class))->toBe($class !== StartJobTool::class)
            ->and((new ReflectionMethod($class, 'operation'))->invoke(new $class()))->toBe($operation)
            ->and(method_exists(Operations::class, $operation))->toBeTrue();
    }

    expect(is_subclass_of(EstimateTool::class, WritesSite::class))->toBeFalse()
        ->and(is_subclass_of(UndoChangeTool::class, DestructiveSite::class))->toBeTrue();
});

it('marks only the tool that starts paid work as spending money', function () {
    $marked = array_filter((new ToolProvider())->tools(), static fn (string $class): bool => is_subclass_of($class, SpendsMoney::class));

    expect(array_values($marked))->toBe([StartJobTool::class])
        // Without eMCP's own contract the write gate stays.
        ->and(is_subclass_of(\Elcreator\aDataForSeo\Mcp\Compat\SpendsMoney::class, WritesSite::class))->toBeTrue();
});

it('asks eMCP for the permission each tool needs and hints exactly the reads as read-only', function () {
    foreach ((new ToolProvider())->tools() as $class) {
        expect(is_subclass_of($class, RequiresPermission::class))->toBeTrue()
            ->and($class::permission())->toBe($class === StartJobTool::class ? 'adataforseo_spend' : 'adataforseo')
            ->and(count((new ReflectionClass($class))->getAttributes(IsReadOnly::class)))->toBe(is_subclass_of($class, WritesSite::class) || is_subclass_of($class, SpendsMoney::class) ? 0 : 1, $class);
    }
});
