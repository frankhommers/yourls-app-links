<?php
if (!defined('YOURLS_ABSPATH')) exit;

function hmm_open_app_templates(): array {
    return yourls_get_option('hmm_open_templates', \HmmOpen\Templates::presets());
}

function hmm_open_save_templates(array $rows, ?bool $preferDirect = null): void {
    $definitions=[];
    $routes=hmm_open_routes();
    $direct=$routes['direct'];
    foreach ($rows as $row) {
        if (!is_array($row)) throw new InvalidArgumentException('Invalid app settings.');
        $key=trim(hmm_open_input($row,'key'));
        if (hmm_open_input($row,'remove')==='1') { unset($direct[$key]); continue; }
        $targets=hmm_open_row_targets($row);
        if ($key==='' && trim(hmm_open_input($row,'label'))==='' && trim(hmm_open_input($row,'path'))==='' && !$targets && trim(hmm_open_input($row,'direct'))==='') continue;
        if (isset($definitions[$key])) throw new InvalidArgumentException('Each app must have a unique key.');
        if (array_key_exists('direct', $row)) {
            unset($direct[$key]);
            $slug=trim(hmm_open_input($row,'direct'));
            $direct[$key]=$slug!==''?$slug:$key;
        }
        $rules=trim(hmm_open_input($row,'constraints'));
        $constraints=$rules==='' ? [] : json_decode($rules,true,16,JSON_THROW_ON_ERROR);
        if (!is_array($constraints)) throw new InvalidArgumentException('Constraints must be a JSON object.');
        // Single-target apps keep the legacy 'uri' format, so 0.9.0 can still read them.
        $definitions[$key]=\HmmOpen\Templates::store(['label'=>trim(hmm_open_input($row,'label')), 'path'=>trim(hmm_open_input($row,'path')), 'constraints'=>$constraints, 'targets'=>$targets]);
    }
    $apps=\HmmOpen\Templates::compile($definitions);
    $site=strtolower((string)parse_url(YOURLS_SITE,PHP_URL_HOST));
    foreach ($apps as $app) foreach ($app['targets'] as $target) {
        if (!empty($target['origin']) && strtolower((string)parse_url($target['origin'],PHP_URL_HOST))===$site) throw new InvalidArgumentException('An https template cannot point to this YOURLS installation.');
    }
    foreach (hmm_open_app_templates() as $key=>$unused) {
        if (!isset($definitions[$key])) unset($direct[$key]);
    }
    foreach ($definitions as $key=>$definition) if (empty($direct[$key])) $direct[$key]=$key;
    $routes['direct']=$direct;
    if ($preferDirect!==null) $routes['prefer_direct']=$preferDirect;
    $routes=hmm_open_validate_routes($routes, yourls_apply_filter('hmm_open_apps', $apps));
    foreach ($direct as $slug) {
        if (yourls_keyword_is_taken($slug) || yourls_is_page($slug)) throw new InvalidArgumentException('The route '.$slug.' is already used by a short link or page.');
    }
    // Validate both sets before saving either; retain the existing storage format.
    yourls_update_option('hmm_open_templates',$definitions);
    yourls_update_option('hmm_open_routes',$routes);
    hmm_open_rekey_owners();
}

/** Targets of a submitted row: the 'targets' list (empty and removed rows dropped) or a legacy 'uri'. */
function hmm_open_row_targets(array $row): array {
    if (!isset($row['targets'])) {
        $uri=trim(hmm_open_input($row,'uri'));
        return $uri==='' ? [] : [['label'=>trim(hmm_open_input($row,'label')),'uri'=>$uri]];
    }
    if (!is_array($row['targets'])) throw new InvalidArgumentException('Invalid targets.');
    $targets=[];
    foreach ($row['targets'] as $t) {
        if (!is_array($t)) throw new InvalidArgumentException('Invalid targets.');
        if (hmm_open_input($t,'remove')==='1') continue;
        $label=trim(hmm_open_input($t,'label')); $uri=trim(hmm_open_input($t,'uri'));
        if ($label==='' && $uri==='') continue;
        $targets[]=['label'=>$label,'uri'=>$uri];
    }
    return $targets;
}

/**
 * Identities change when an app switches between one and several targets.
 * Move each linked short URL to its identity under the saved configuration;
 * entries whose keyword no longer resolves stay as they are (explicit choice needed).
 */
function hmm_open_rekey_owners(): void {
    $owners=yourls_get_option('hmm_open_owners',[]);
    if (!$owners) return;
    $rekeyed=[];
    foreach ($owners as $id=>$keyword) {
        $new=(string)$id;
        try {
            $row=yourls_get_keyword_infos((string)$keyword,false);
            $uri=$row ? hmm_open_target((string)$row['url']) : null;
            if ($uri!==null) $new=hmm_open_identity($uri);
        } catch (InvalidArgumentException $e) { /* Keep the entry unchanged. */ }
        if (!isset($rekeyed[$new])) $rekeyed[$new]=$keyword;
    }
    if ($rekeyed!==$owners) yourls_update_option('hmm_open_owners',$rekeyed);
}

/** Normalize one submitted app form to a save_templates row. */
function hmm_open_app_row(array $input): array {
    $row=[];
    foreach (['key','label','direct','path','constraints'] as $field) $row[$field]=trim(hmm_open_input($input,$field));
    $row['targets']=[];
    foreach (is_array($input['targets']??null) ? $input['targets'] : [] as $t) {
        if (!is_array($t)) continue;
        $row['targets'][]=['label'=>trim(hmm_open_input($t,'label')),'uri'=>trim(hmm_open_input($t,'uri'))]+(hmm_open_input($t,'remove')==='1' ? ['remove'=>'1'] : []);
    }
    // Legacy single-URI form field.
    if (!$row['targets'] && trim(hmm_open_input($input,'uri'))!=='') $row['targets'][]=['label'=>$row['label'],'uri'=>trim(hmm_open_input($input,'uri'))];
    return $row;
}

/** Current registrations as form rows (constraints as JSON text). */
function hmm_open_app_rows(): array {
    $rows=[]; $direct=hmm_open_routes()['direct'];
    foreach (hmm_open_app_templates() as $key=>$d) {
        $n=\HmmOpen\Templates::normalize($d);
        $rows[$key]=['key'=>$key,'direct'=>$direct[$key]??'','label'=>$n['label'],'path'=>$n['path'],'targets'=>$n['targets'],
            'constraints'=>json_encode((object)(is_array($n['constraints']) ? $n['constraints'] : []),JSON_UNESCAPED_SLASHES)];
    }
    return $rows;
}

/** Save one app (new when $original is ''). Returns the saved key. */
function hmm_open_save_app(array $input, string $original): string {
    $row=hmm_open_app_row($input);
    if ($row['key']==='') throw new InvalidArgumentException('Enter an app key.');
    $rows=hmm_open_app_rows();
    if ($original!=='' && !isset($rows[$original])) throw new InvalidArgumentException('This app no longer exists.');
    if ($original==='' && isset($rows[$row['key']])) throw new InvalidArgumentException('An app with this key already exists.');
    if ($original!=='') {
        // Replace in place so the order of apps is kept.
        $replaced=[];
        foreach ($rows as $key=>$r) $replaced[]=$key===$original ? $row : $r;
        $rows=$replaced;
    } else $rows[]=$row;
    hmm_open_save_templates(array_values($rows));
    return $row['key'];
}

function hmm_open_delete_app(string $key): void {
    $rows=hmm_open_app_rows();
    if (!isset($rows[$key])) throw new InvalidArgumentException('This app no longer exists.');
    if (count($rows)===1) throw new InvalidArgumentException('Keep at least one app.');
    $rows[$key]['remove']='1';
    hmm_open_save_templates(array_values($rows));
}
