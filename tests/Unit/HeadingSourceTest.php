<?php

use Elcreator\aDataForSeo\Analysis\HeadingSource;
use Elcreator\aDataForSeo\Models\Issue;
use Elcreator\aDataForSeo\Services\Actor;
use Elcreator\aDataForSeo\Services\Fixes;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    adfsReset();
    $this->views = sys_get_temp_dir() . '/adfs-views-' . getmypid();
    @mkdir($this->views . '/parts', 0775, true);
    config(['view.paths' => [$this->views]]);
});

afterEach(function () {
    adfsRemoveTree($this->views);
    config(['view.paths' => []]);
});

function adfsTemplate(string $content, array $attributes = []): int
{
    return (int) DB::table('site_templates')->insertGetId($attributes + ['templatename' => 'Tool', 'content' => $content]);
}

it('names the empty field the template prints the heading from', function () {
    $id = adfsDocument('maker', ['template' => adfsTemplate('<!-- <h1>[*pagetitle*]</h1> --><h1 class="x">[*longtitle*]</h1>[*content*]')]);
    $advice = HeadingSource::advice($id);

    expect($advice['text'])->toContain('“longtitle”')->toContain('the template “Tool”')->toContain('empty')
        ->and($advice['steps'])->toHaveCount(1)
        ->and($advice['steps'][0])->toMatchArray(['open' => 'document', 'id' => $id, 'code' => null]);
});

it('follows chunks and template variables', function () {
    DB::table('site_htmlsnippets')->insert([['name' => 'header', 'snippet' => '<header>{{title? &a=`1`}}</header>'], ['name' => 'title', 'snippet' => '<h1>[*h1text*]</h1>']]);
    $variable = DB::table('site_tmplvars')->insertGetId(['name' => 'h1text', 'caption' => 'Heading on the page', 'default_text' => '']);
    $id = adfsDocument('maker', ['template' => adfsTemplate('{{header}}[*content*]')]);

    expect(HeadingSource::advice($id)['text'])->toContain('“Heading on the page”')->toContain('the chunk “title”');

    DB::table('site_tmplvar_contentvalues')->insert(['tmplvarid' => $variable, 'contentid' => $id, 'value' => 'Make <b>worksheets</b>']);
    $advice = HeadingSource::advice($id);

    expect($advice['text'])->toContain('“Make worksheets”')->and($advice['steps'][0]['open'])->toBe('chunk')->and($advice['steps'][0]['id'])->toBe(2);
});

it('gives the line to paste when neither the template nor the content has a heading', function () {
    $template = adfsTemplate('{{missing}}<main>[*content*]</main>');
    $widget = '<script>var s = "<h1>drawn</h1>";' . str_repeat('x < y; ', 300000) . '</script>';
    $id = adfsDocument('maker', ['template' => $template, 'pagetitle' => 'Cut & paste', 'content' => $widget]);
    adfsDocument('other', ['template' => $template]);
    $steps = HeadingSource::advice($id)['steps'];

    expect($steps)->toHaveCount(2)
        ->and($steps[0])->toMatchArray(['open' => 'document', 'id' => $id, 'code' => '<h1>Cut &amp; paste</h1>'])
        ->and($steps[1])->toMatchArray(['open' => 'template', 'id' => $template, 'code' => '<h1>[*pagetitle*]</h1>'])
        ->and($steps[1]['text'])->toContain('(2)');

    // A page with a heading of its own would get a second one from the template.
    adfsDocument('third', ['template' => $template, 'content' => '<h1>Mine</h1>']);
    expect(array_column(HeadingSource::advice($id)['steps'], 'open'))->toBe(['document']);
});

it('does not send to the content a template never prints, or to a template that is not there', function () {
    $id = adfsDocument('maker', ['template' => adfsTemplate('<main>[[List]]</main>')]);
    $blank = adfsDocument('blank');

    expect(array_column(HeadingSource::advice($id)['steps'], 'open'))->toBe(['template'])
        ->and(array_column(HeadingSource::advice($blank)['steps'], 'open'))->toBe(['document'])
        ->and(HeadingSource::advice(999))->toBeNull();
});

it('says where the heading is when it is there now', function () {
    $id = adfsDocument('maker', ['template' => adfsTemplate('[*content*]'), 'content' => '<h1>Make a <i>sheet</i></h1>']);
    expect(HeadingSource::advice($id)['text'])->toContain('“Make a sheet”')->toContain('the field “content”');
});

it('believes the page when a heading of the template does not reach it', function () {
    DB::table('site_htmlsnippets')->insert(['name' => 'header', 'snippet' => '<h1>[(site_name)]</h1>']);
    $template = adfsTemplate('{{header}}[*content*]');
    $id = adfsDocument('maker', ['template' => $template, 'pagetitle' => 'Maker']);
    $page = '<script>draw("<h1>My saved</h1>")</script><main>tool</main>';

    expect(HeadingSource::advice($id)['text'])->toContain('the chunk “header”')
        ->and(array_column(HeadingSource::advice($id, $page)['steps'], 'code'))->toBe(['<h1>Maker</h1>', '<h1>[*pagetitle*]</h1>'])
        ->and(HeadingSource::advice($id, $page . '<h1>Added <b>today</b></h1>'))->toMatchArray(['steps' => []])
        ->and(HeadingSource::advice($id, $page . '<h1>Added <b>today</b></h1>')['text'])->toContain('“Added today”');
});

it('reads the view file the CMS renders instead of the template, with its includes', function () {
    file_put_contents($this->views . '/tool.blade.php', "@include('parts.head')\n{!! \$documentObject['content'] !!}");
    file_put_contents($this->views . '/parts/head.blade.php', "<h1>{{ \$documentObject['longtitle'] }}</h1>");
    $id = adfsDocument('maker', ['template' => adfsTemplate('<h1>[*pagetitle*]</h1>', ['templatealias' => 'tool'])]);
    $stored = adfsDocument('stored', ['template' => adfsTemplate('<h1>[*introtext*]</h1>', ['templatealias' => 'tool', 'templatesource' => 'db'])]);

    expect(HeadingSource::advice($id)['text'])->toContain('“longtitle”')->toContain('views/parts/head.blade.php')
        ->and(HeadingSource::advice($stored)['text'])->toContain('“introtext”');

    file_put_contents($this->views . '/parts/head.blade.php', '');
    expect(HeadingSource::advice($id)['steps'][1]['code'])->toBe("<h1>{{ \$documentObject['pagetitle'] }}</h1>");
});

it('reaches the dialog of the finding', function () {
    adfsAdmin(1);
    $project = adfsProject();
    $id = adfsDocument('maker', ['template' => adfsTemplate('<h1>[*longtitle*]</h1>')]);
    $issue = Issue::query()->create(['project_id' => $project->id, 'source' => 'audit', 'code' => 'no_h1', 'severity' => 'low', 'url' => 'https://example.test/maker', 'url_hash' => 'x',
        'document_id' => $id, 'fix' => 'manual', 'details' => [], 'status' => Issue::OPEN]);

    expect((new Fixes(Actor::for(1)))->previewIssue($issue)['advice']['text'])->toContain('“longtitle”')
        ->and((new Fixes(Actor::for(1)))->previewIssue($issue->forceFill(['code' => 'no_canonical']))['advice'])->toBeNull();
});
