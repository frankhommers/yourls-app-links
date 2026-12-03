<?php
if (!defined('YOURLS_ABSPATH')) exit;

/** Recognize a registered app URI or one of this installation's app URLs. */
function hmm_open_target(string $url): ?string {
    $router=hmm_open_router();
    $base=rtrim(YOURLS_SITE,'/');
    if (stripos($url,\HmmOpen\Router::MARKER)===0) return $router->validateUri($url);
    // Ordinary web short links stay native; only template matches are app links.
    if (strpos($url,$base.'/')!==0) return $router->appLink($url);
    $request=rtrim((string)parse_url(YOURLS_SITE,PHP_URL_PATH),'/').substr($url,strlen($base));
    [$request,$fragment]=array_pad(explode('#',$request,2),2,null);
    $match=hmm_open_match($request);
    if ($match===null) return null;
    if ($match['route']==='') throw new InvalidArgumentException('Provide an app destination, not a gateway URL.');
    $uri=$router->resolve($match['route']);
    if ($fragment!==null && strpos($match['route'],'_/')===0 && !str_contains($uri,'#')) $uri=$router->validateUri($uri.'#'.$fragment);
    return $uri;
}

function hmm_open_identity(string $uri): string {
    $router=hmm_open_router();
    return hash('sha256',$router->resolve($router->simplify($uri)));
}

function hmm_open_native_error(string $message, int $code=400): array {
    return ['status'=>'fail','code'=>'error:open-links','message'=>$message,'errorCode'=>(string)$code,'statusCode'=>$code];
}

function hmm_open_native_add($pre, $url, $keyword='', $title='') {
    static $inside=false;
    if ($inside || $pre!==yourls_shunt_default()) return $pre;
    try {
        $uri=hmm_open_target(trim((string)$url));
        if ($uri===null) return $pre;
        if (yourls_is_valid_user()!==true && !(hmm_open_auto_enabled() && hmm_open_auto_context()===$uri)) return hmm_open_native_error('Sign in to YOURLS to create app links.',403);
        $matches=hmm_open_candidates($uri);
        if (count($matches)===1) hmm_open_register_owner($uri,(string)array_key_first($matches));
        $destination=hmm_open_link($uri);
        if ($matches && !yourls_allow_duplicate_longurls()) {
            $owner=hmm_open_owner($uri);
            if ($owner===null) return hmm_open_native_error('Several short links already point to this destination ('.implode(', ',array_keys($matches)).'). Choose which one counts under App Links → Linked short URLs.',409);
            $destination=$matches[$owner];
        }
        $inside=true;
        try { $result=yourls_add_new_link($destination,$keyword,$title ?: 'App Links',(int)($_REQUEST['rowid']??1)); }
        finally { $inside=false; }
        if (isset($result['url']['keyword'])) {
            hmm_open_register_owner($uri,(string)$result['url']['keyword']);
            $result['appurl']=hmm_open_link($uri);
        }
        return $result;
    } catch (InvalidArgumentException $e) { return hmm_open_native_error($e->getMessage()); }
}

function hmm_open_native_edit($pre, $unused, $url, $keyword, $newkeyword='', $title='') {
    static $inside=false;
    if ($inside || $pre!==yourls_shunt_default()) return $pre;
    try {
        $uri=hmm_open_target(trim((string)$url));
        if ($uri===null) return $pre;
        if (yourls_is_valid_user()!==true) return hmm_open_native_error('Sign in to YOURLS to edit app links.',403);
        $inside=true;
        try { return yourls_edit_link(hmm_open_link($uri),$keyword,$newkeyword,$title); }
        finally { $inside=false; }
    } catch (InvalidArgumentException $e) { return hmm_open_native_error($e->getMessage()); }
}

function hmm_open_after_edit($result, $url, $keyword, $newkeyword, $title) {
    if (($result['status']??'')!=='success' || yourls_is_valid_user()!==true) return $result;
    try {
        $uri=hmm_open_target($url);
        if ($uri===null) return $result;
        $id=hmm_open_identity($uri); $owners=yourls_get_option('hmm_open_owners',[]);
        if (($owners[$id]??null)===$keyword) {
            $owners[$id]=$newkeyword; yourls_update_option('hmm_open_owners',$owners);
        } else hmm_open_register_owner($uri,$newkeyword);
    } catch (InvalidArgumentException $e) { /* Ordinary edits remain native. */ }
    return $result;
}

function hmm_open_register_owner(string $uri,string $keyword): void {
    $id=hmm_open_identity($uri); $owners=yourls_get_option('hmm_open_owners',[]);
    // First authenticated creation owns the readable URL. Never replace a current owner
    // because a duplicate was created. A deleted or changed owner is replaced only when
    // the new keyword is the only short link for this destination.
    if (!isset($owners[$id]) || !hmm_open_owner_is_current($id,(string)$owners[$id])) {
        $matches=hmm_open_candidates($uri);
        if (count($matches)===1 && isset($matches[$keyword])) {
            $owners[$id]=$keyword; yourls_update_option('hmm_open_owners',$owners);
        }
    }
}

/** True when the keyword still exists and points to the destination with this identity. */
function hmm_open_owner_is_current(string $id, string $keyword): bool {
    $row=yourls_get_keyword_infos($keyword,false);
    if (!$row) return false;
    try { $target=hmm_open_target((string)$row['url']); return $target!==null && hmm_open_identity($target)===$id; }
    catch (InvalidArgumentException $e) { return false; }
}

function hmm_open_saved_rows(): array {
    $table=YOURLS_DB_TABLE_URL;
    return yourls_get_db()->fetchAll("SELECT keyword,url FROM `$table`");
}

function hmm_open_candidates(string $uri): array {
    $id=hmm_open_identity($uri); $matches=[];
    foreach (hmm_open_saved_rows() as $row) {
        $row=(array)$row;
        try {
            $target=hmm_open_target($row['url']);
            if ($target!==null && hmm_open_identity($target)===$id) $matches[(string)$row['keyword']]=$row['url'];
        } catch (InvalidArgumentException $e) { /* A legacy invalid destination is not an owner. */ }
    }
    return $matches;
}

function hmm_open_owner(string $uri): ?string {
    $owners=yourls_get_option('hmm_open_owners',[]); $id=hmm_open_identity($uri);
    if (isset($owners[$id])) {
        $keyword=(string)$owners[$id]; $row=yourls_get_keyword_infos($keyword,false);
        if (!$row) return null;
        try { $target=hmm_open_target($row['url']); return $target!==null && hmm_open_identity($target)===$id ? $keyword : null; }
        catch (InvalidArgumentException $e) { return null; }
    }
    // Compatibility for existing links: a single matching row is unambiguous.
    // Public reads never create rows or persist ownership.
    $matches=hmm_open_candidates($uri);
    return count($matches)===1 ? (string)array_key_first($matches) : null;
}

function hmm_open_save_owners(array $selected): void {
    $owners=yourls_get_option('hmm_open_owners',[]);
    foreach ($selected as $id=>$keyword) {
        if ($keyword==='') continue;
        if (!is_string($keyword)) throw new InvalidArgumentException('Invalid linked short URL.');
        $row=yourls_get_keyword_infos($keyword,false);
        $uri=$row ? hmm_open_target($row['url']) : null;
        if ($uri===null || hmm_open_identity($uri)!==$id) throw new InvalidArgumentException('The linked short URL must be an existing short link to this app destination.');
        $owners[$id]=$keyword;
    }
    yourls_update_option('hmm_open_owners',$owners);
}
