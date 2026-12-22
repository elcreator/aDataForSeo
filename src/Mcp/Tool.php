<?php

namespace Elcreator\aDataForSeo\Mcp;

use Elcreator\aDataForSeo\Services\Actor;
use Elcreator\aDataForSeo\Services\WorkbenchException;
use EvolutionCMS\eMCP\Contracts\RequiresPermission;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool as McpTool;

/**
 * An MCP tool over {@see Operations}. eMCP runs the request as the token
 * owner, so `Actor::current()` is that manager; no tool takes a user argument.
 * eMCP hides the tool from managers without {@see permission()}; the services check it again.
 * Loaded only when eMCP (and Laravel MCP) is installed.
 */
abstract class Tool extends McpTool implements RequiresPermission
{
    protected const PERMISSION = 'adataforseo';

    public static function permission(): string|array
    {
        return static::PERMISSION;
    }

    abstract protected function operation(): string;

    /** The argument every tool takes: which sMultisite domain it is about. */
    protected function site(JsonSchema $schema): mixed
    {
        return $schema->string()->description('With sMultisite: the site, by its key or domain. Omit for the main site; an unknown name is answered with the list of sites. Ids belong to one site.');
    }

    public function handle(Request $request): ResponseFactory
    {
        try {
            return Response::structured(Operations::{$this->operation()}(Actor::current(), $request->all()));
        } catch (WorkbenchException $e) {
            throw ValidationException::withMessages($e->errors ?: [$e->error => Operations::explain($e)]);
        }
    }
}
