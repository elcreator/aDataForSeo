<?php

namespace Elcreator\aDataForSeo\Analysis;

use Elcreator\aDataForSeo\Support\Lang;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Where the main heading (H1) of one document comes from: which field of it, printed by which
 * template, chunk or view file. So the hint names the field to fill in, not "most templates".
 *
 * The page itself only says whether the heading is there now; a heading in a template may be
 * switched off by a plugin or a condition.
 */
final class HeadingSource
{
    /** Document fields and the labels the manager's own form gives them. */
    private const LABELS = [
        'pagetitle' => 'resource_title', 'longtitle' => 'long_title', 'description' => 'resource_description',
        'introtext' => 'resource_summary', 'menutitle' => 'resource_opt_menu_title', 'content' => 'resource_content',
    ];

    private const DEPTH = 6;

    private const CONTENT = '/\[\*#?content\b|documentObject\[[\'"]content[\'"]\]|documentContent/';

    /** @var array<int, array{type: string, id: ?int, name: string, code: string}> the template first, then what it includes */
    private array $parts = [];

    private function __construct(private readonly object $document, private readonly ?object $template, private readonly ?string $page)
    {
    }

    /**
     * @param string|null $page the page as visitors get it now; null when it could not be read
     * @return array{text: string, steps: array<int, array{text: string, code: ?string, open: string, id: int, label: string}>}|null
     *         null when the document is not there
     */
    public static function advice(int $documentId, ?string $page = null): ?array
    {
        $document = DB::table('site_content')->where('id', $documentId)->first();

        if ($document === null) {
            return null;
        }

        $template = (int) ($document->template ?? 0) > 0 ? DB::table('site_templates')->where('id', (int) $document->template)->first() : null;

        return (new self($document, $template, $page))->build();
    }

    private function build(): array
    {
        $now = $this->page === null ? '' : self::text((string) self::heading($this->page));

        if ($now !== '') {
            return ['text' => Lang::get('aDataForSeo::global.heading_now', ['value' => mb_strimwidth($now, 0, 120, '…')]), 'steps' => []];
        }

        $this->collect();

        foreach ($this->parts as $part) {
            $heading = self::heading($part['code']);

            if ($heading === null) {
                continue;
            }

            $empty = $filled = null;

            foreach (self::fields($heading) as $field) {
                $value = $this->value($field);
                $value === '' ? $empty ??= $field : $filled ??= $value;
            }

            if ($filled !== null || $empty === null) {
                if ($this->page !== null) {
                    continue;
                }

                return $this->present($part, (string) $filled);
            }

            return [
                'text' => Lang::get('aDataForSeo::global.heading_field_empty', ['place' => self::place($part), 'field' => $this->label($empty)]),
                'steps' => [$this->documentStep(Lang::get('aDataForSeo::global.heading_fill', ['field' => $this->label($empty)]))],
            ];
        }

        $printsContent = $this->template === null || array_filter($this->parts, static fn (array $p) => preg_match(self::CONTENT, $p['code']) === 1) !== [];
        $own = $printsContent ? self::heading((string) $this->document->content) : null;

        return $own !== null && $this->page === null ? $this->present(['type' => 'field', 'id' => null, 'name' => $this->label('content'), 'code' => ''], self::text($own)) : $this->missing($printsContent);
    }

    private function missing(bool $printsContent): array
    {
        $title = trim((string) $this->document->pagetitle);
        $steps = [];

        if ($printsContent) {
            $steps[] = $this->documentStep(
                Lang::get('aDataForSeo::global.heading_add_to_content', ['field' => $this->label('content')]),
                '<h1>' . htmlspecialchars($title, ENT_NOQUOTES) . '</h1>'
            );
        }

        if ($this->template !== null) {
            $pages = DB::table('site_content')->where('template', $this->template->id)->where('deleted', 0)->where('published', 1);
            $count = (clone $pages)->count();

            // Pages of this template that bring a heading of their own would get a second one.
            if (!$printsContent || !$this->othersHaveOwn($pages)) {
                $file = $this->parts[0]['type'] === 'file';
                $steps[] = [
                    'text' => Lang::get('aDataForSeo::global.heading_add_to_template', ['n' => $count, 'place' => self::place($this->parts[0])]),
                    'code' => $file ? "<h1>{{ \$documentObject['pagetitle'] }}</h1>" : '<h1>[*pagetitle*]</h1>',
                    'open' => 'template', 'id' => (int) $this->template->id, 'label' => Lang::get('aDataForSeo::global.heading_open_template'),
                ];
            }
        }

        return [
            'text' => $this->template === null
                ? Lang::get('aDataForSeo::global.heading_missing_blank', ['field' => $this->label('content')])
                : Lang::get($printsContent ? 'aDataForSeo::global.heading_missing' : 'aDataForSeo::global.heading_missing_template', ['place' => self::place($this->parts[0]), 'field' => $this->label('content')]),
            'steps' => $steps,
        ];
    }

    private function othersHaveOwn(Builder $pages): bool
    {
        foreach ((clone $pages)->where('content', 'like', '%<h1%')->where('id', '<>', $this->document->id)->select('content')->cursor() as $page) {
            if (self::heading((string) $page->content) !== null) {
                return true;
            }
        }

        return false;
    }

    /** Added since the audit, or printed only under a condition. */
    private function present(array $part, string $value): array
    {
        $steps = match ($part['type']) {
            'field' => [$this->documentStep('')],
            'file' => [],
            default => [['text' => '', 'code' => null, 'open' => $part['type'], 'id' => (int) $part['id'], 'label' => Lang::get('aDataForSeo::global.heading_open_' . $part['type'])]],
        };

        return [
            'text' => Lang::get('aDataForSeo::global.heading_present' . ($value === '' ? '' : '_value'), ['place' => self::place($part), 'value' => mb_strimwidth($value, 0, 120, '…')]),
            'steps' => $steps,
        ];
    }

    private function documentStep(string $text, ?string $code = null): array
    {
        return ['text' => $text, 'code' => $code, 'open' => 'document', 'id' => (int) $this->document->id, 'label' => Lang::get('aDataForSeo::global.heading_open_document', ['id' => (int) $this->document->id])];
    }

    private static function place(array $part): string
    {
        return Lang::get('aDataForSeo::global.heading_in_' . $part['type'], ['name' => $part['name']]);
    }

    private function collect(): void
    {
        if ($this->template === null) {
            return;
        }

        $file = $this->viewFile();

        if ($file !== null) {
            $this->addFile($file, 0);
        } else {
            $this->addCode('template', (int) $this->template->id, (string) $this->template->templatename, (string) $this->template->content, 0);
        }
    }

    private function addCode(string $type, int $id, string $name, string $code, int $depth): void
    {
        foreach ($this->parts as $part) {
            if ($part['type'] === $type && $part['id'] === $id) {
                return;
            }
        }

        $code = self::clean($code);
        $this->parts[] = ['type' => $type, 'id' => $id, 'name' => $name, 'code' => $code];

        if ($depth >= self::DEPTH || !preg_match_all('/\{\{\s*([^{}?$@]+?)\s*(?:\?[^{}]*)?\}\}/u', $code, $m)) {
            return;
        }

        foreach (array_unique($m[1]) as $name) {
            $chunk = DB::table('site_htmlsnippets')->where('name', explode(':', $name)[0])->first();

            if ($chunk !== null && !(int) ($chunk->disabled ?? 0)) {
                $this->addCode('chunk', (int) $chunk->id, (string) $chunk->name, (string) $chunk->snippet, $depth + 1);
            }
        }
    }

    private function addFile(string $file, int $depth): void
    {
        $name = 'views/' . $file;

        if ($depth > self::DEPTH || in_array($name, array_column($this->parts, 'name'), true)) {
            return;
        }

        $code = '';

        foreach (self::viewPaths() as $path) {
            if (is_file($path . '/' . $file)) {
                $code = self::clean((string) @file_get_contents($path . '/' . $file));
                break;
            }
        }

        $this->parts[] = ['type' => 'file', 'id' => null, 'name' => $name, 'code' => $code];
        preg_match_all('/@(?:extends|include(?:If|When|First)?)\(\s*[\'"]([\w.\/-]+)[\'"]/', $code, $m);

        foreach (array_unique($m[1]) as $view) {
            $included = self::find($view);

            if ($included !== null) {
                $this->addFile($included, $depth + 1);
            }
        }
    }

    /** The file the CMS renders instead of the template's text, in the order TemplateProcessor looks for it. */
    private function viewFile(): ?string
    {
        if ((string) ($this->template->templatesource ?? '') === 'db') {
            return null;
        }

        $names = ['tpl-' . $this->template->id . '_doc-' . $this->document->id, 'doc-' . $this->document->id, 'tpl-' . $this->template->id];
        $alias = (string) ($this->template->templatealias ?? '');

        foreach (array_merge($names, $alias === '' ? [] : [$alias]) as $name) {
            $file = self::find($name);

            if ($file !== null) {
                return $file;
            }
        }

        return null;
    }

    private static function find(string $view): ?string
    {
        $name = str_replace('.', '/', $view);

        if (!preg_match('#^[\w/-]+$#', $name)) {
            return null;
        }

        foreach (self::viewPaths() as $path) {
            foreach (['blade.php', 'latte', 'twig', 'tpl', 'php', 'html'] as $extension) {
                if (is_file($path . '/' . $name . '.' . $extension)) {
                    return $name . '.' . $extension;
                }
            }
        }

        return null;
    }

    /** @return string[] */
    private static function viewPaths(): array
    {
        $paths = array_map(static fn ($p) => rtrim((string) $p, '/\\'), (array) config('view.paths', []));

        return array_values(array_unique(array_merge(defined('EVO_BASE_PATH') ? [rtrim((string) EVO_BASE_PATH, '/\\') . '/views'] : [], $paths)));
    }

    /** Without what never shows: comments, and headings a script would draw. */
    private static function clean(string $code): string
    {
        // Possessive: a page may hold a whole application, megabytes of script in one tag.
        return preg_replace('/<!--(?:[^-]++|-(?!->))*+-->|\{\{--(?:[^-]++|-(?!-\}\}))*+--\}\}|<script\b(?:[^<]++|<(?!\/script>))*+<\/script>/i', '', $code) ?? $code;
    }

    private static function heading(string $code): ?string
    {
        return preg_match('/<h1\b[^>]*>(.*?)<\/h1>/is', self::clean($code), $m) ? $m[1] : null;
    }

    /** @return string[] */
    private static function fields(string $heading): array
    {
        preg_match_all('/\[\*#?([\w-]+)|documentObject\[[\'"]([\w-]+)[\'"]\]/', $heading, $m, PREG_SET_ORDER);

        return array_values(array_unique(array_map(static fn (array $f) => (string) end($f), $m)));
    }

    private function value(string $field): string
    {
        if (property_exists($this->document, $field)) {
            return self::text((string) $this->document->{$field});
        }

        $variable = DB::table('site_tmplvars')->where('name', $field)->first();

        if ($variable === null) {
            return '';
        }

        $value = DB::table('site_tmplvar_contentvalues')->where('tmplvarid', $variable->id)->where('contentid', $this->document->id)->value('value');

        return self::text((string) ($value ?? $variable->default_text ?? ''));
    }

    private static function text(string $html): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5)));
    }

    /** The label as the manager sees it in the document's form. */
    private function label(string $field): string
    {
        if (isset(self::LABELS[$field])) {
            try {
                $label = (string) __('global.' . self::LABELS[$field]);
            } catch (Throwable) {
                $label = '';
            }

            return $label === '' || str_starts_with($label, 'global.') ? $field : $label;
        }

        return (string) (DB::table('site_tmplvars')->where('name', $field)->value('caption') ?: $field);
    }
}
