<?php
// The route table. Each route maps to the same behaviour as the Python version.
use App\Domain\Changelog;
use App\Domain\Events;
use App\Domain\Notices;
use App\Domain\Projects;
use App\Domain\QaCheck;
use App\Domain\Settings;
use App\Domain\SubjectGate;
use App\Domain\SubjectLines;
use App\Imaging\Cuts;
use App\Imaging\HtmlBuilder;
use App\Imaging\Slices;
use App\Lib\Http;
use App\Lib\Invalid;
use App\Lib\Router;
use App\Lib\Store;
use App\Lib\Support;
use App\Pipeline\Jobs;
use App\Services\Claude;

const DESIGN_TYPES = ['.png', '.jpg', '.jpeg', '.psd'];

/** The design file from a multipart request, or null. */
function uploadedDesign(): ?array
{
    $file = $_FILES['design'] ?? null;
    return ($file && $file['error'] === UPLOAD_ERR_OK && $file['name'] !== '') ? $file : null;
}

function jsonBody(): array
{
    return Http::input();
}

function notFoundTemplate(string $id): void
{
    if (!Support::isValidJobId($id)) {
        Http::json(['error' => 'Job not found.'], 404);
    }
}

$router = new Router();

// ---- interface ----
$router->add('GET', '/', function () {
    $imgurReady = (bool) getenv('IMGUR_CLIENT_ID');
    $aiReady = (bool) getenv('ANTHROPIC_API_KEY');
    $markets = SubjectLines::MARKETS;
    $areas = Changelog::AREAS;
    $statuses = Changelog::STATUSES;
    header('Content-Type: text/html; charset=utf-8');
    include Support::root() . '/templates/index.php';
    exit;
});

// ---- settings ----
$router->add('GET', '/api/settings', fn() => Http::json(['features' => Settings::FEATURES, 'values' => Settings::all()]));
$router->add('PATCH', '/api/settings', fn() => Http::json(['values' => Settings::update(jsonBody())]));

// ---- construct: runs ----
$router->add('POST', '/jobs', function () {
    $file = uploadedDesign();
    if ($file === null) {
        Http::text('Choose a design file first.', 400);
    }
    $upload = ($_POST['upload'] ?? '') === 'on';
    if ($upload && !Settings::isEnabled('imgur_upload')) {
        Http::text('Imgur upload is turned off in Settings.', 400);
    }
    if ($upload && !getenv('IMGUR_CLIENT_ID')) {
        Http::text('Set IMGUR_CLIENT_ID before uploading to Imgur.', 400);
    }
    $slicesText = trim((string) ($_POST['slices'] ?? '1'));
    if (!ctype_digit($slicesText)) {
        Http::text('Slices must be a whole number.', 400);
    }
    $suffix = strtolower('.' . pathinfo($file['name'], PATHINFO_EXTENSION));
    if (!in_array($suffix, DESIGN_TYPES, true)) {
        Http::text('Upload a PNG, JPG, or PSD file.', 400);
    }
    $cutsText = trim((string) ($_POST['cuts'] ?? ''));
    $altPrefix = trim((string) ($_POST['alt'] ?? '')) ?: pathinfo($file['name'], PATHINFO_FILENAME);

    $id = Jobs::prepare();
    $folder = Jobs::dir($id);
    $source = $folder . '/source' . $suffix;
    move_uploaded_file($file['tmp_name'], $source);

    if ($cutsText !== '') {
        try {
            $height = Slices::size($source)[1];
        } catch (\Throwable $e) {
            Support::rrmdir($folder);
            Http::text('Could not read this design file. Try exporting it again.', 400);
        }
        $result = Cuts::validate($cutsText, $height);
        if ($result['rejected'] || !$result['accepted']) {
            Support::rrmdir($folder);
            $problems = implode('; ', array_map(fn($r) => '"' . $r['value'] . '" (' . $r['reason'] . ')', $result['rejected']));
            Http::text('Cut rows need fixing: ' . ($problems !== '' ? $problems : 'no valid rows found') . '.', 400);
        }
    }

    Jobs::start($id, [
        'source' => $source,
        'stem' => pathinfo($file['name'], PATHINFO_FILENAME),
        'cuts_text' => $cutsText,
        'slices' => (int) $slicesText ?: 1,
        'upload' => $upload,
        'alt_prefix' => $altPrefix,
        'psd_guides_on' => Settings::isEnabled('psd_guides'),
        'compress_on' => Settings::isEnabled('compression'),
    ]);
    Jobs::spawn($id);
    header('Location: /?job=' . $id, true, 303);
    exit;
}, 'construct');

$router->add('GET', '/api/jobs/{id}', function (array $p) {
    Http::json(Jobs::read($p['id']));
});

$router->add('GET', '/jobs/{id}/thumbs/{name}', function (array $p) {
    notFoundTemplate($p['id']);
    Http::file(Jobs::dir($p['id']) . '/thumbs/' . basename($p['name']), 'image/jpeg');
});

$router->add('GET', '/jobs/{id}/files/{name}', function (array $p) {
    notFoundTemplate($p['id']);
    $name = basename($p['name']);
    $mime = str_ends_with(strtolower($name), '.png') ? 'image/png' : 'image/jpeg';
    Http::file(Jobs::dir($p['id']) . '/compressed/' . $name, $mime);
});

$router->add('POST', '/api/preview', function () {
    $file = uploadedDesign();
    if ($file === null) {
        Http::json(['error' => 'Choose a design file first.'], 400);
    }
    $suffix = strtolower('.' . pathinfo($file['name'], PATHINFO_EXTENSION));
    if (!in_array($suffix, DESIGN_TYPES, true)) {
        Http::json(['error' => 'Upload a PNG, JPG, or PSD file.'], 400);
    }
    $dir = Support::jobsDir() . '/_previews';
    if (!is_dir($dir)) {
        mkdir($dir, 0775, true);
    }
    $temp = $dir . '/' . Support::id(8) . $suffix;
    move_uploaded_file($file['tmp_name'], $temp);
    try {
        [$width, $height] = Slices::size($temp);
        $guides = ($suffix === '.psd' && Settings::isEnabled('psd_guides')) ? Cuts::fromPsd($temp, $height) : [];
        $thumbnail = Slices::previewDataUri($temp);
    } catch (\Throwable $e) {
        Http::json(['error' => 'Could not read this file. Try exporting it again.'], 400);
    } finally {
        @unlink($temp);
    }
    Http::json(['width' => $width, 'height' => $height, 'guides' => $guides, 'thumbnail' => $thumbnail]);
}, 'construct');

$router->add('POST', '/api/cuts/validate', function () {
    $data = jsonBody();
    $height = !empty($data['height']) ? (int) $data['height'] : null;
    Http::json(Cuts::validate((string) ($data['text'] ?? ''), $height));
}, 'construct');

$router->add('POST', '/api/jobs/{id}/rebuild', function (array $p) {
    $job = Jobs::read($p['id']);
    if (($job['status'] ?? '') !== 'done') {
        throw new Invalid('This run is not finished yet.');
    }
    $byName = [];
    foreach ($job['slices'] as $slice) {
        $byName[$slice['name']] = $slice;
    }
    $chosen = [];
    $seen = [];
    foreach (jsonBody()['order'] ?? [] as $name) {
        if (isset($byName[$name]) && !isset($seen[$name])) {
            $chosen[] = $byName[$name];
            $seen[$name] = true;
        }
    }
    if (!$chosen) {
        throw new Invalid('Keep at least one slice.');
    }
    $html = HtmlBuilder::build(array_map(fn($s) => ['url' => $s['link'] ?? $s['name'], 'alt' => $s['alt']], $chosen));
    file_put_contents(Jobs::dir($p['id']) . '/email.html', $html);
    Jobs::update($p['id'], ['slices' => $chosen, 'html' => $html]);
    Http::json(['html' => $html, 'slices' => $chosen]);
}, 'construct');

// ---- subject lines ----
$router->add('POST', '/api/subject-lines/score', function () {
    $data = jsonBody();
    $market = (string) ($data['market'] ?? 'MY');
    $lines = array_slice(array_values(array_filter(array_map(fn($l) => trim((string) $l), (array) ($data['lines'] ?? [])), fn($l) => $l !== '')), 0, 20);
    Http::json(array_map(fn($line) => array_merge(['line' => $line], SubjectLines::score($line, $market)), $lines));
}, 'subject_scoring');

$router->add('POST', '/api/subject-lines/generate', function () {
    $data = jsonBody();
    Http::json(Claude::candidates((string) ($data['brief'] ?? ''), (string) ($data['market'] ?? 'MY')));
}, 'subject_generation');

$router->add('GET', '/api/subject-gate', fn() => Http::json([
    'threshold' => SubjectGate::ACCEPT_THRESHOLD,
    'records' => SubjectGate::records(),
]), 'subject_scoring');

$router->add('POST', '/api/subject-gate', function () {
    $data = jsonBody();
    Http::json(SubjectGate::record($data['line'] ?? null, $data['score'] ?? null, $data['tested_by'] ?? null), 201);
}, 'subject_scoring');

// ---- QA ----
$router->add('POST', '/api/qa', function () {
    $data = jsonBody();
    Http::json(QaCheck::run((string) ($data['html'] ?? ''), (string) ($data['market'] ?? 'MY')));
}, 'qa_check');

// ---- projects ----
$router->add('GET', '/api/projects', fn() => Http::json(Projects::all()), 'projects');
$router->add('POST', '/api/projects', fn() => Http::json(Projects::create(jsonBody()), 201), 'projects');
$router->add('POST', '/api/projects/sample', fn() => Http::json(Projects::createSample(), 201), 'projects');
$router->add('PATCH', '/api/projects/{id}', fn(array $p) => Http::json(Projects::update($p['id'], jsonBody())), 'projects');
$router->add('DELETE', '/api/projects/{id}', function (array $p) {
    Projects::deleteSample($p['id']);
    Http::json(['deleted' => $p['id']]);
}, 'projects');
$router->add('POST', '/api/projects/{id}/items', fn(array $p) => Http::json(Projects::addItem($p['id'], jsonBody()), 201), 'projects');
$router->add('PATCH', '/api/projects/{id}/items/{item}', fn(array $p) => Http::json(Projects::updateItem($p['id'], $p['item'], jsonBody())), 'projects');
$router->add('POST', '/api/projects/{id}/items/{item}/notes', fn(array $p) => Http::json(Projects::addNote($p['id'], $p['item'], jsonBody()), 201), 'projects');

// ---- change log ----
$router->add('GET', '/api/changelog', fn() => Http::json(Changelog::all()), 'changelog');
$router->add('POST', '/api/changelog', fn() => Http::json(Changelog::add(jsonBody()), 201), 'changelog');

// ---- usage records ----
$router->add('GET', '/api/events/summary', fn() => Http::json(Events::summary(30)));
$router->add('POST', '/api/events', function () {
    $data = jsonBody();
    $kind = $data['kind'] ?? '';
    if ($kind === 'qa') {
        Events::record('qa', ['failures' => (int) ($data['failures'] ?? 0), 'warnings' => (int) ($data['warnings'] ?? 0)]);
    } elseif ($kind === 'download') {
        Events::record('download');
    } elseif ($kind === 'ready') {
        Events::record('ready', ['seconds' => (float) ($data['seconds'] ?? 0)]);
    } else {
        Http::json(['error' => 'Unknown event.'], 400);
    }
    Http::json(['recorded' => $kind], 201);
});

// ---- domain notices ----
$router->add('GET', '/api/notices', fn() => Http::json([
    'notices' => Notices::all(),
    'domains' => Notices::domains(),
    'markets' => SubjectLines::MARKETS,
]), 'domain_notices');
$router->add('POST', '/api/notices', fn() => Http::json(Notices::create(jsonBody()), 201), 'domain_notices');
$router->add('PUT', '/api/notices/domains', fn() => Http::json(['domains' => Notices::setDomains((array) (jsonBody()['domains'] ?? []))]), 'domain_notices');
$router->add('POST', '/api/notices/{id}/link-test', function (array $p) {
    $data = jsonBody();
    Http::json(Notices::recordLinkTest($p['id'], $data['tester'] ?? '', !empty($data['confirmed'])));
}, 'domain_notices');
$router->add('POST', '/api/notices/{id}/download', function (array $p) {
    $notice = Notices::recordDownload($p['id'], jsonBody()['downloaded_by'] ?? '');
    Events::record('download');
    $slug = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($notice['title'])), '-') ?: 'notice';
    header('Content-Type: text/html; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $slug . '.html"');
    echo $notice['html'];
    exit;
}, 'domain_notices');

return $router;
