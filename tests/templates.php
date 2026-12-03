<?php
declare(strict_types=1);
define('YOURLS_ABSPATH', __DIR__);
define('YOURLS_SITE', 'https://links.example');
require __DIR__.'/yourls-stubs.php';
require __DIR__.'/../open-links/plugin.php';
$state['authenticated']=true;
require __DIR__.'/run.php';
use HmmOpen\Templates;
use HmmOpen\Router;
$base=['label'=>'Example','path'=>'{workspace}/{item...}','uri'=>'example://open?space={workspace}&item={item}'];
$r=new Router(Templates::compile(['example'=>$base]));
same($r->resolve('example/Team%20A/Folder/Caf%C3%A9%20%26%20tea'), 'example://open?space=Team%20A&item=Folder%2FCaf%C3%A9%20%26%20tea');
same($r->simplify('example://open?item=Folder%2FNote&space=Team+A'), 'example/Team%20A/Folder/Note');
foreach (['example://open?space=a&item=b&extra=true','example://open?space=a&space=b&item=c','example://open?space=a&item=..','example://open?space=a&item=a%2F%2Fb','example://open?space=a&item=x#heading'] as $uri) same($r->resolve($r->simplify($uri)),$uri);
foreach ([['uri'=>'javascript:{workspace}:{item}'],['path'=>'{workspace}/{missing}'],['path'=>'{workspace}/{workspace}'],['path'=>'{workspace...}/{item}'],['path'=>'../{workspace}/{item}'],['path'=>'{workspace}[/{item...}]'],['uri'=>'example:{workspace}{item}'],['uri'=>'example:?space={workspace}&space={item}'],['constraints'=>['missing'=>'alphanumeric']],['constraints'=>['workspace'=>'arbitrary-regex']]] as $change) rejects(fn()=>Templates::compile(['example'=>array_replace($base,$change)]));
$defs=Templates::presets();$defs['example']=$base;
$rows=[];foreach($defs as $key=>$d)$rows[]=['key'=>$key]+$d+['constraints'=>'{}'];
// POST constraints are text, including for presets.
foreach($rows as &$row)$row['constraints']=is_array($row['constraints'])?json_encode((object)$row['constraints']):$row['constraints'];unset($row);
hmm_open_save_templates($rows);
same(hmm_open_link('example://open?space=Team&item=Folder%2FNote'),'https://links.example/example/Team/Folder/Note');
$_REQUEST=['uri'=>'example://open?space=Team&item=Note'];same(hmm_open_api_convert()['url'],'https://links.example/example/Team/Note');
$_REQUEST=['url'=>'https://links.example/example/Team/Note'];same(hmm_open_api_resolve()['uri'],'example://open?space=Team&item=Note');
same(hmm_open_api_apps()['apps'][3]['uri_template'],$base['uri']);
$before=hmm_open_app_templates();$invalid=$rows;$invalid[3]['uri']='https://{workspace}.example.com/{item}';rejects(fn()=>hmm_open_save_templates($invalid));same(hmm_open_app_templates(),$before);
yourls_update_option('hmm_open_routes',['gateways'=>['_'],'primary'=>'_','direct'=>['example'=>'x'],'prefer_direct'=>true]);
same(hmm_open_link('example://open?space=Team&item=Note'),'https://links.example/x/Team/Note');
$remove=$rows;$remove[3]['remove']='1';hmm_open_save_templates($remove);same(isset(hmm_open_routes()['direct']['example']),false);
ob_start();hmm_open_app_form(['key'=>'bad','label'=>'<script>alert(1)</script>','path'=>'{id}','uri'=>'example:{id}','constraints'=>'{}'],'bad');$html=ob_get_clean();same(str_contains($html,'<script>'),false);same(str_contains($html,'&lt;script&gt;'),true);
echo "$count total router and template checks passed.\n";

$rows[3]['direct']='example';
hmm_open_save_templates($rows);
same(hmm_open_link('example://open?space=Team&item=Note'),'https://links.example/example/Team/Note');
$before=$state['options'];
$collision=$rows;$collision[3]['direct']='_';rejects(fn()=>hmm_open_save_templates($collision));same($state['options'],$before);
yourls_insert_link_in_db('https://example.org','taken');
$collision[3]['direct']='taken';rejects(fn()=>hmm_open_save_templates($collision));same($state['options'],$before);
$rows[3]['direct']='';hmm_open_save_templates($rows);same(hmm_open_routes()['direct']['example'],'example');
ob_start();hmm_open_routes_form();$gateways=ob_get_clean();same(str_contains($gateways,'name="direct['),false);
ob_start();hmm_open_app_form(hmm_open_app_rows()['example'],'example');$apps=ob_get_clean();same(str_contains($apps,'name="app[direct]"'),true);
// Single-app save, rename and delete keep the other apps.
hmm_open_save_app(['key'=>'example2']+hmm_open_app_rows()['example'],'example');same(array_keys(hmm_open_app_templates()),['obsidian','vscode','spotify','example2']);same(isset(hmm_open_routes()['direct']['example']),false);
rejects(fn()=>hmm_open_save_app(['key'=>'obsidian','label'=>'X','path'=>'{id}','uri'=>'x:{id}'],''));
hmm_open_delete_app('example2');same(array_keys(hmm_open_app_templates()),['obsidian','vscode','spotify']);
// https templates: fixed host only, exact matches only.
$web=new Router(Templates::compile(['ali'=>['label'=>'AliExpress','path'=>'{id}','uri'=>'https://www.aliexpress.com/item/{id}.html','constraints'=>['id'=>'alphanumeric']]]+Templates::presets()));
same($web->simplify('https://www.aliexpress.com/item/123.html'),'ali/123');
same($web->resolve('ali/123'),'https://www.aliexpress.com/item/123.html');
same($web->matchesWebApp('https://www.aliexpress.com/item/123.html?spm=1'),false);
foreach (['https://evil.example/','https://www.aliexpress.com.evil.example/item/1.html','https://www.aliexpress.com/item/1.html#x','https://www.aliexpress.com/item/a%2Fb.html','http://www.aliexpress.com/item/1.html'] as $uri) rejects(fn()=>$web->validateUri($uri));
rejects(fn()=>$web->resolve('_/https://evil.example/'));
foreach (['https://{host}/{id}','https:{id}','https://www.Example.com/{id}','https://user@example.com/{id}','http://example.com/{id}','https://example.com{id}'] as $uri) rejects(fn()=>Templates::compile(['w'=>['label'=>'W','path'=>'{id}','uri'=>$uri]]));
rejects(fn()=>hmm_open_save_templates([['key'=>'self','label'=>'Self','path'=>'{id}','uri'=>'https://links.example/x/{id}']]));
echo "Direct route placement, single-app and https template checks passed.\n";
// Multi-target templates (Task 1).
$ali=['label'=>'AliExpress','path'=>'{orderId}[/{productId}]','constraints'=>[],'targets'=>[
  ['label'=>'Order','uri'=>'https://www.aliexpress.com/p/order/detail.html?orderId={orderId}'],
  ['label'=>'Product','uri'=>'https://www.aliexpress.com/item/{productId}.html']]];
$c=Templates::compile(['ali'=>$ali])['ali'];
same(count($c['targets']),2);
// Numeric constraint: digits only, also for optional segments.
$num=Templates::compile(['ali'=>['constraints'=>['orderId'=>'numeric','productId'=>'numeric']]+$ali])['ali'];
same(($num['canonical'])(($num['values'])('8123/1005')),'8123/1005');
foreach (['81a3','8123/10x5','-1','1.5','８'] as $bad) rejects(fn()=>($num['values'])($bad));
rejects(fn()=>($num['encode'])('https://www.aliexpress.com/p/order/detail.html?orderId=abc'));
same((new Router(['ali'=>$num]+Templates::compile(Templates::presets())))->appLink('https://www.aliexpress.com/p/order/detail.html?orderId=abc'),null);
same(($c['render'])(($c['values'])('8123/1005')),[['label'=>'Order','uri'=>'https://www.aliexpress.com/p/order/detail.html?orderId=8123'],['label'=>'Product','uri'=>'https://www.aliexpress.com/item/1005.html']]);
same(($c['render'])(($c['values'])('8123')),[['label'=>'Order','uri'=>'https://www.aliexpress.com/p/order/detail.html?orderId=8123']]);
same(($c['encode'])('https://www.aliexpress.com/p/order/detail.html?orderId=8123'),'8123');
same(($c['encode'])('https://www.aliexpress.com/item/1005.html'),null);
same(($c['web_match'])('https://www.aliexpress.com/item/1005.html'),true);
same(Templates::normalize(['label'=>'X','path'=>'{id}','uri'=>'x:{id}'])['targets'],[['label'=>'X','uri'=>'x:{id}']]);
same(array_key_exists('uri',Templates::store(Templates::normalize(['label'=>'X','path'=>'{id}','uri'=>'x:{id}']))),true);
same(array_key_exists('targets',Templates::store(Templates::normalize($ali))),true);
foreach ([
  ['targets'=>[]],
  ['targets'=>array_fill(0,11,['label'=>'T','uri'=>'x:{orderId}'])],
  ['targets'=>[['label'=>'A','uri'=>'x:{orderId}'],['label'=>'A','uri'=>'y:{orderId}']]],
  ['targets'=>[['label'=>'','uri'=>'x:{orderId}'],['label'=>'B','uri'=>'y:{orderId}']]],
  ['targets'=>[['label'=>'A','uri'=>'x:{orderId}'],['label'=>'B','uri'=>'y:{missing}']]],
  ['targets'=>[['label'=>'A','uri'=>'x:{orderId}'],['label'=>'B','uri'=>'https://{orderId}.example/x']]],
] as $change) rejects(fn()=>Templates::compile(['ali'=>array_replace($ali,$change)]));
// Nested optional segments: the inner one only inside the outer one.
$sku=['label'=>'Ali','path'=>'{orderId}[/{productId}[/{skuId}]]','constraints'=>['orderId'=>'numeric','productId'=>'numeric','skuId'=>'numeric'],'targets'=>[
  ['label'=>'Order','uri'=>'https://www.aliexpress.com/p/order/detail.html?orderId={orderId}'],
  ['label'=>'Product','uri'=>'https://www.aliexpress.com/item/{productId}.html?x=1[&skuId={skuId}]']]];
$s=Templates::compile(['ali'=>$sku])['ali'];
same(($s['values'])('81'),['orderId'=>'81']);
same(($s['values'])('81/10'),['orderId'=>'81','productId'=>'10']);
same(($s['values'])('81/10/12'),['orderId'=>'81','productId'=>'10','skuId'=>'12']);
same(($s['canonical'])(($s['values'])('81/10/12')),'81/10/12');
same(($s['canonical'])(['orderId'=>'81','skuId'=>'12']),'81');
same(array_column(($s['render'])(($s['values'])('81/10/12')),'uri'),['https://www.aliexpress.com/p/order/detail.html?orderId=81','https://www.aliexpress.com/item/10.html?x=1&skuId=12']);
foreach (['81/10/12/9','81/10/x','81//12'] as $bad) rejects(fn()=>($s['values'])($bad));
same((new Router(Templates::compile(['ali'=>$sku])))->resolve('ali/81/10/12'),'app-links:ali/81/10/12');
same(($s['values'])('81/10'),['orderId'=>'81','productId'=>'10']);
$deep=Templates::compile(['x'=>['label'=>'X','path'=>'{a}[/{b}[/{c}[/{d...}]]]','uri'=>'x:{a}','constraints'=>[]]])['x'];
same(($deep['values'])('1/2/3/4/5'),['a'=>'1','b'=>'2','c'=>'3','d'=>'4/5']);
same(($deep['canonical'])(['a'=>'1','b'=>'2','d'=>'4']),'1/2');
foreach (['{a}[/{b}][/{c}]','{a}[/{b...}[/{c}]]','{a}[/{b}]/{c}','{a}[/{b}[/{c}]/x]','{a}[/[/{c}]{b}]','{a}[/{b}[/{c}]','{a}[/{b}]]','{a}[/{b}/{c}]','{a}[/{b}[/{c}][/{d}]]','[/{a}]'] as $bad) {
  rejects(fn()=>Templates::compile(['x'=>['label'=>'X','path'=>$bad,'uri'=>'x:{a}','constraints'=>[]]]));
}
echo "Multi-target template checks passed.\n";
// Router: marker identity and visible targets (Task 2).
$r=new Router(Templates::compile(['ali'=>$ali]+Templates::presets()));
same($r->resolve('ali/8123/1005'),'app-links:ali/8123/1005');
same($r->resolve('ali/a%20b'),'app-links:ali/a%20b');
same($r->targets('ali/a%20b')[0]['uri'],'https://www.aliexpress.com/p/order/detail.html?orderId=a%20b');
same(count($r->targets('ali/8123/1005')),2);
same($r->isMulti('ali'),true);same($r->isMulti('spotify'),false);
same($r->simplify('app-links:ali/8123'),'ali/8123');
same($r->simplify('https://www.aliexpress.com/p/order/detail.html?orderId=8123'),'ali/8123');
same($r->appLink('https://www.aliexpress.com/p/order/detail.html?orderId=8123'),'app-links:ali/8123');
same($r->appLink('https://www.aliexpress.com/item/1005.html'),null);
same($r->appLink('https://example.org/x'),null);
same($r->appLink('spotify:track:abc'),'spotify:track:abc');
same($r->appLink('unknown:x'),null);
same($r->targets('spotify/track/abc'),[['label'=>'Open in app','uri'=>'spotify:track:abc']]);
same($r->validateUri('https://www.aliexpress.com/item/1005.html'),'https://www.aliexpress.com/item/1005.html');
same($r->validateUri('app-links:ali/8123'),'app-links:ali/8123');
foreach (['_/app-links:ali/8123','_/app-links%3Aali%2F8123','_/APP-LINKS:ali/8123','ali/8123/','ali/'] as $route) rejects(fn()=>$r->resolve($route));
rejects(fn()=>$r->validateUri('app-links:spotify/track/abc'));
rejects(fn()=>$r->validateUri('app-links:ali/8123/'));

// One target using only part of the path also uses route identity.
$partial=['label'=>'Ali','path'=>'{orderId}[/{productId}]','uri'=>'https://www.aliexpress.com/p/order/detail.html?orderId={orderId}'];
$rp=new Router(Templates::compile(['ali'=>$partial]));
same($rp->resolve('ali/1/2'),'app-links:ali/1/2');
same($rp->targets('ali/1/2'),[['label'=>'Ali','uri'=>'https://www.aliexpress.com/p/order/detail.html?orderId=1']]);
echo "Multi-target router checks passed.\n";
// Saving targets and owner re-key (Task 4).
$rows=array_values(hmm_open_app_rows());
$rows[]=['key'=>'example','label'=>'Example','direct'=>'','path'=>'{workspace}/{item...}','constraints'=>'','uri'=>'example://open?space={workspace}&item={item}'];
hmm_open_save_templates($rows);
same(isset($state['options']['hmm_open_templates']['example']['uri']),true);
same(isset($state['options']['hmm_open_templates']['example']['targets']),false);
yourls_insert_link_in_db('https://links.example/example/Team/Note','ownr');
yourls_insert_link_in_db('https://links.example/example/Team/Note','ownr2');
$owners=yourls_get_option('hmm_open_owners',[]);$owners[hmm_open_identity('example://open?space=Team&item=Note')]='ownr';$owners['deadbeef']='gone';yourls_update_option('hmm_open_owners',$owners);
same(hmm_open_owner(hmm_open_target('https://links.example/example/Team/Note')),'ownr');
$multi=array_values(hmm_open_app_rows());
foreach ($multi as &$row) if ($row['key']==='example') { $row['targets']=[['label'=>'Open','uri'=>'example://open?space={workspace}&item={item}'],['label'=>'Space only','uri'=>'example://space?id={workspace}'],['label'=>'','uri'=>'']]; unset($row['uri']); } unset($row);
hmm_open_save_templates($multi);
same(count($state['options']['hmm_open_templates']['example']['targets']),2);
same(hmm_open_owner(hmm_open_target('https://links.example/example/Team/Note')),'ownr');
same(yourls_get_option('hmm_open_owners',[])['deadbeef'],'gone');
same(count(hmm_open_app_rows()['example']['targets']),2);
ob_start();hmm_open_app_form(hmm_open_app_rows()['example'],'example');$form=ob_get_clean();
same(str_contains($form,'name="app[targets][1][uri]" value="example://space?id={workspace}"'),true);
same(str_contains($form,'name="app[targets][2][label]"'),true);
same(str_contains($form,'name="app[targets][0][remove]"'),true);
// A single target keeps its own label (stored next to the legacy uri).
$stored=Templates::store(Templates::normalize(['label'=>'Ali','path'=>'{orderId}','targets'=>[['label'=>'Order','uri'=>'x:{orderId}']]]));
same([$stored['uri'],$stored['target_label']],['x:{orderId}','Order']);
same(Templates::normalize($stored)['targets'],[['label'=>'Order','uri'=>'x:{orderId}']]);
same(array_key_exists('target_label',Templates::store(Templates::normalize(['label'=>'Ali','path'=>'{id}','uri'=>'x:{id}']))),false);
// Final review fixes: open-convert follows the native creation rule; the marker scheme is never a template.
$rows=array_values(hmm_open_app_rows());$rows[]=['key'=>'ali','label'=>'AliExpress','direct'=>'','path'=>'{orderId}[/{productId}]','constraints'=>'','targets'=>$ali['targets']];
hmm_open_save_templates($rows);
$_REQUEST=['uri'=>'https://www.aliexpress.com/item/1005.html'];same(hmm_open_api_convert()['status'],'fail');
$_REQUEST=['uri'=>'https://www.aliexpress.com/p/order/detail.html?orderId=8123'];same(hmm_open_api_convert()['url'],'https://links.example/ali/8123');
$_REQUEST=['uri'=>'spotify:track:abc'];same(hmm_open_api_convert()['url'],'https://links.example/spotify/track/abc');
foreach (['app-links:loop/{x}','APP-LINKS:loop/{x}'] as $uri) rejects(fn()=>Templates::compile(['loop'=>['label'=>'Loop','path'=>'{x}','uri'=>$uri]]));
echo "Target saving and owner re-key checks passed.\n";
// Nested direct routes: the longest route wins; /ali/o/{orderId} opens only the order.
$rows=array_values(hmm_open_app_rows());
$rows[]=['key'=>'ali-order','label'=>'Order','direct'=>'ali/o','path'=>'{orderId}','constraints'=>'{"orderId":"numeric"}','targets'=>[['label'=>'Order','uri'=>'https://www.aliexpress.com/p/order/detail.html?orderId={orderId}']]];
hmm_open_save_templates($rows);
same(hmm_open_routes()['direct']['ali-order'],'ali/o');
same(hmm_open_match('/ali/o/8123'),['root'=>'ali/o','route'=>'ali-order/8123']);
same(hmm_open_match('/ali/8123/1005'),['root'=>'ali','route'=>'ali/8123/1005']);
same(hmm_open_match('/ali/o'),['root'=>'ali/o','route'=>'ali-order/']);
same(hmm_open_match('/ali/ox/1'),['root'=>'ali','route'=>'ali/ox/1']);
same(hmm_open_router()->resolve(hmm_open_match('/ali/o/8123')['route']),'https://www.aliexpress.com/p/order/detail.html?orderId=8123');
same(hmm_open_reserved(false,'ali'),true);
// The readable link for an order URL still uses the first matching app (ali).
same(hmm_open_link('app-links:ali/8123'),'https://links.example/ali/8123');
same(hmm_open_link('https://www.aliexpress.com/p/order/detail.html?orderId=8123'),'https://links.example/ali/8123');
foreach (['ali/','/ali','ali//o','ali/O','admin/x','ali/o/p/q/r','a/'.str_repeat('b',41)] as $bad) {
  $r=$rows;$r[count($r)-1]['direct']=$bad;$before=$state['options'];rejects(fn()=>hmm_open_save_templates($r));same($state['options'],$before);
}
$r=$rows;$r[count($r)-1]['direct']='taken/o';rejects(fn()=>hmm_open_save_templates($r));
foreach (['go/x'] as $bad) rejects(fn()=>hmm_open_validate_routes(['gateways'=>[$bad],'primary'=>$bad,'direct'=>[]]));
echo "Nested direct route checks passed.\n";



