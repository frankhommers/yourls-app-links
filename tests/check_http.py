"""Integration tests against php -S 127.0.0.1:18974 tests/server.php."""
import json, urllib.request, urllib.parse, urllib.error
BASE='http://127.0.0.1:18974/short/'
def req(url,values=None,method=None):
    data=urllib.parse.urlencode(values).encode() if values is not None else None
    try:r=urllib.request.urlopen(urllib.request.Request(url,data=data,method=method))
    except urllib.error.HTTPError as e:r=e
    return r.status,r.headers,r.read().decode()
def request(path,values=None,method=None):return req(BASE+path,values,method)
def state():return json.loads(req('http://127.0.0.1:18974/__test/state')[2])
def configure(values):return req('http://127.0.0.1:18974/__test/admin',values)
def api(action,**values):return request('yourls-api.php',dict(signature='test-signature',action=action,**values))
req('http://127.0.0.1:18974/__test/reset',{},'POST')
before=state()
for path in ['_/','open/','_/javascript:alert(1)']:
    status,headers,body=request(path)
    assert status==404 and '<form' not in body and 'id="launch"' not in body,path
    assert 'no-store' in headers['Cache-Control']
assert request('_/',{'uri':'spotify:track:abc'})[0]==405
assert request('_/',method='DELETE')[0]==405
assert state()==before
assert request('ordinary')[2]=='YOURLS passthrough'
# Two legacy rows for one destination are ambiguous until the administrator chooses.
assert request('obsidian/MijnVault/MijnNotitie')[0]==200
assert 'id="short-url"' not in request('obsidian/MijnVault/MijnNotitie')[2]
assert request('inbox')[0]==200
assert state()['rows']['inbox']['clicks']==1
status,_,html=configure({'operation':'owners'})
assert status==403
status,_,html=req('http://127.0.0.1:18974/__test/admin')
assert 'Create a YOURLS short link' not in html and 'Open the link converter' not in html
import re
owner_id=re.search(r'name="owners\[([a-f0-9]+)\]"',html)[1]
status,_,html=configure({'operation':'owners','nonce':'test-nonce',f'owners[{owner_id}]':'inbox'})
assert 'Linked short URLs saved' in html
for path in ['obsidian/MijnVault/MijnNotitie','_/obsidian/MijnVault/MijnNotitie','open/obsidian/MijnVault/MijnNotitie']:
    assert request(path)[0]==200
assert state()['rows']['inbox']['clicks']==4
assert request('legacy')[0]==200
assert state()['rows']['legacy']['clicks']==1
before=state()
for path in ['inbox','obsidian/MijnVault/MijnNotitie']:
    assert request(path,method='HEAD')[0]==200
assert state()==before
# Native authenticated creation creates one row and returns both addresses.
uri='obsidian://open?vault=Team%20A&file=Folder%2FCaf%C3%A9.md'
assert request('yourls-api.php',{'action':'shorturl','url':uri})[0]==403
before=state()
status,_,body=api('shorturl',url=uri,keyword='team')
data=json.loads(body);assert status==200 and data['shorturl']==BASE+'team'
assert data['appurl']==BASE+'obsidian/Team%20A/Folder/Caf%C3%A9.md'
assert len(state()['rows'])==len(before['rows'])+1
assert state()['rows']['team']['clicks']==0
assert request('team')[0]==200
assert request('obsidian/Team%20A/Folder/Caf%C3%A9.md')[0]==200
assert request('_/obsidian://open?vault=Team%20A&file=Folder%2FCaf%C3%A9.md')[0]==200
assert state()['rows']['team']['clicks']==3
assert len([l for l in state()['logs'] if l['keyword']=='team'])==3
assert request('yourls-api.php',{'action':'open-convert','uri':uri})[0]==403
before=state()
status,_,body=api('open-convert',uri='spotify:track:prospective')
assert status==200 and json.loads(body)['url']==BASE+'spotify/track/prospective'
status,_,html=request('spotify/track/prospective');assert status==200 and 'id="short-url"' not in html
assert state()==before
# Settings and custom app registration still work, with automatic direct routes.
_,_,body=api('open-apps');data=json.loads(body)
fields={'operation':'app-save','nonce':'test-nonce','original':'','app[key]':'example','app[label]':'Example','app[direct]':'','app[path]':'{workspace}/{item...}','app[uri]':'example://open?space={workspace}&item={item}','app[constraints]':''}
assert configure({k:v for k,v in fields.items() if k!='nonce'})[0]==403
assert 'App “example” saved.' in configure(fields)[2]
assert api('shorturl',url='example://open?space=Team&item=Folder%2FNote',keyword='custom')[0]==200
assert request('example/Team/Folder/Note')[0]==200
edit=fields|{'original':'example'}
before=state()['options']
assert 'unique name' in configure(edit|{'app[direct]':'_'})[2]
assert state()['options']==before
html=configure(edit|{'app[direct]':'inbox'})[2]
assert 'Not saved:' in html and 'already used' in html and 'value="inbox"' in html
assert state()['options']==before
# A rejected template keeps the edit form with the submitted values.
html=configure(fields|{'app[key]':'webby','app[uri]':'https://{workspace}.example/{item}'})[2]
assert 'Not saved:' in html and 'name="app[targets][0][uri]" value="https://{workspace}.example/{item}"' in html and 'webby' in html
assert state()['options']==before
# Fixed-host https templates: only exact matches become app links.
ali={'operation':'app-save','nonce':'test-nonce','original':'','app[key]':'aliexpress','app[label]':'AliExpress','app[direct]':'','app[path]':'{id}','app[uri]':'https://www.aliexpress.com/item/{id}.html','app[constraints]':'{"id":"alphanumeric"}'}
assert 'App “aliexpress” saved.' in configure(ali)[2]
status,_,body=api('shorturl',url='https://www.aliexpress.com/item/1005006.html',keyword='ali')
assert status==200 and json.loads(body)['appurl']==BASE+'aliexpress/1005006',body
status,_,body=request('aliexpress/1005006');assert status==200 and 'href="https://www.aliexpress.com/item/1005006.html"' in body
assert state()['rows']['ali']['clicks']==1
status,_,body=api('shorturl',url='https://example.org/page',keyword='web')
assert status==200 and 'appurl' not in json.loads(body) and state()['rows']['web']['url']=='https://example.org/page'
status,_,body=api('shorturl',url='https://www.aliexpress.com/item/1005006.html?spm=x',keyword='aliq')
assert status==200 and state()['rows']['aliq']['url']=='https://www.aliexpress.com/item/1005006.html?spm=x'
for path in ['_/https://evil.example/','_/https%3A%2F%2Fevil.example%2F','_/https://www.aliexpress.com/other','_/http://www.aliexpress.com/item/1.html']:
    assert request(path)[0]==404,path
assert request('_/https://www.aliexpress.com/item/77.html')[0]==200
assert 'cannot point to this YOURLS' in configure(ali|{'app[key]':'self','app[uri]':'https://127.0.0.1/{id}'})[2] or 'fixed, lowercase host' in configure(ali|{'app[key]':'self','app[uri]':'https://127.0.0.1/{id}'})[2]
status,_,html=configure({'operation':'app-delete','nonce':'test-nonce','original':'aliexpress'})
assert 'App “aliexpress” removed.' in html and 'aliexpress' not in state()['options']['hmm_open_templates']
# Multi-target apps (Task 3).
ORDER='https://www.aliexpress.com/p/order/detail.html?orderId='
multi={'operation':'app-save','nonce':'test-nonce','original':'','app[key]':'ali2','app[label]':'AliExpress','app[direct]':'','app[path]':'{orderId}[/{productId}]','app[constraints]':'',
  'app[targets][0][label]':'Order <b>x</b>','app[targets][0][uri]':ORDER+'{orderId}',
  'app[targets][1][label]':'Product','app[targets][1][uri]':'https://www.aliexpress.com/item/{productId}.html',
  'app[targets][2][label]':'','app[targets][2][uri]':''}
before=state()['options']
html=configure(multi|{'app[targets][1][label]':'Order <b>x</b>'})[2]
assert 'Not saved:' in html and 'value="https://www.aliexpress.com/item/{productId}.html"' in html and state()['options']==before
assert 'App “ali2” saved.' in configure(multi)[2]
assert len(state()['options']['hmm_open_templates']['ali2']['targets'])==2
status,_,body=request('ali2/8123/1005')
assert status==200 and f'href="{ORDER}8123"' in body and 'href="https://www.aliexpress.com/item/1005.html"' in body,body
assert 'Order &lt;b&gt;x&lt;/b&gt;' in body and '<b>x</b>' not in body and 'id="launch"' not in body
status,_,body=request('ali2/8123')
assert status==200 and 'id="launch"' in body and f'href="{ORDER}8123"' in body
status,_,body=request('ali2/8%228/1')
assert status==200 and f'href="{ORDER}8%228"' in body and '8"8' not in body
for path in ['ali2/8123/','_/app-links:ali2/8123','_/app-links%3Aali2%2F8123','ali2/']:
    assert request(path)[0]==404,path
status,_,body=api('shorturl',url=ORDER+'777',keyword='ord')
assert status==200 and json.loads(body)['appurl']==BASE+'ali2/777',body
assert request('ali2/777')[0]==200 and state()['rows']['ord']['clicks']==1
status,_,body=request('ord');assert status==200 and f'href="{ORDER}777"' in body and state()['rows']['ord']['clicks']==2
status,_,body=api('shorturl',url='https://www.aliexpress.com/item/55.html',keyword='prod')
assert status==200 and 'appurl' not in json.loads(body) and state()['rows']['prod']['url']=='https://www.aliexpress.com/item/55.html'
data=json.loads(api('open-resolve',url=BASE+'ali2/1/2')[2])
assert data['uri']==ORDER+'1' and [t['label'] for t in data['targets']]==['Order <b>x</b>','Product'],data
apps={a['key']:a for a in json.loads(api('open-apps')[2])['apps']}
assert len(apps['ali2']['targets'])==2 and apps['ali2']['uri_template']==ORDER+'{orderId}'
# Removing a target leaves a single-target app stored in the legacy format.
assert 'App “ali3” saved.' in configure(multi|{'app[key]':'ali3','app[path]':'{orderId}','app[targets][1][remove]':'1','app[targets][1][uri]':'https://www.aliexpress.com/item/{orderId}.html'})[2]
stored=state()['options']['hmm_open_templates']['ali3'];assert 'uri' in stored and 'targets' not in stored,stored
settings={'operation':'routes','nonce':'test-nonce','gateways':'go, _','primary':'go','prefer_direct':'1'}
assert 'Routes saved.' in configure(settings)[2]
assert state()['options']['hmm_open_routes']['direct']==state()['options']['hmm_open_routes']['direct'] and 'example' in state()['options']['hmm_open_routes']['direct']
assert request('go/example/Team/Folder/Note')[0]==200
# Special URI options and fragments survive the encoded link without public editing.
uri='obsidian://open?vault=Team&file=Note&newpane=true#Heading'
status,_,body=api('shorturl',url=uri,keyword='fragment');assert status==200
path=json.loads(body)['appurl'][len(BASE):]
status,_,body=request(path);assert status==200 and 'newpane=true#Heading' in body
assert 'location.hash' not in body
print('HTTP checks passed: no public creation; native authenticated shorturl; shared exact counts; HEAD exclusion; explicit legacy owner; automatic routes; app/gateway settings; Unicode and lossless fragments.')

# Linked short URL is displayed; copying has no HTTP action.
status,_,html=request('team')
assert f'value="{BASE}team"' in html and 'id="copy-short-url"' in html
assert 'navigator.clipboard.writeText' in html
before=state()
assert configure({'operation':'auto','auto_create':'1'})[0]==403
assert state()==before
assert 'Automatic creation settings saved.' in configure({'operation':'auto','auto_create':'1','nonce':'test-nonce'})[2]
before=state()
assert request('spotify/track/auto123',method='HEAD')[0]==200
assert state()==before
status,_,html=request('spotify/track/auto123')
assert status==200 and 'id="short-url"' in html
added=set(state()['rows'])-set(before['rows']);assert len(added)==1
key=added.pop();assert state()['rows'][key]['clicks']==1
status,_,html=request('spotify/track/auto123')
assert f'value="{BASE}{key}"' in html
assert state()['rows'][key]['clicks']==2 and len(state()['rows'])==len(before['rows'])+1
assert request('yourls-api.php',{'action':'shorturl','url':'spotify:track:blocked'})[0]==403
before=state()
status,_,html=request('ali2/999/5');assert status==200 and 'id="short-url"' in html
added=set(state()['rows'])-set(before['rows']);assert len(added)==1
assert state()['rows'][added.pop()]['url']==BASE+'ali2/999/5'
assert 'Automatic creation settings saved.' in configure({'operation':'auto','nonce':'test-nonce'})[2]
before=state();assert request('spotify/track/noauto')[0]==200;assert state()==before
print('Short URL display and opt-in auto creation checks passed: default off, auth/nonce, HEAD, first click, reuse, no public API bypass.')

# Signed-in visitors get a "Create short link" button instead of automatic creation.
def login(on):req('http://127.0.0.1:18974/__test/login',{'on':'1' if on else ''},'POST')
SHOP='https://shop.example/order?id='
shop={'operation':'app-save','nonce':'test-nonce','original':'','app[key]':'shop','app[label]':'Shop','app[direct]':'','app[path]':'{orderId}[/{productId}]','app[constraints]':'{"orderId":"numeric","productId":"numeric"}',
  'app[targets][0][label]':'Order','app[targets][0][uri]':SHOP+'{orderId}',
  'app[targets][1][label]':'Product','app[targets][1][uri]':'https://shop.example/item/{productId}'}
assert 'App “shop” saved.' in configure(shop)[2]
shop_o={'operation':'app-save','nonce':'test-nonce','original':'','app[key]':'shop-order','app[label]':'Shop order','app[direct]':'shop/o','app[path]':'{orderId}','app[constraints]':'{"orderId":"numeric"}',
  'app[targets][0][label]':'Order','app[targets][0][uri]':SHOP+'{orderId}'}
assert 'App “shop-order” saved.' in configure(shop_o)[2]
before=state()
_,_,html=request('spotify/track/btn123')
assert 'id="create-short-url"' not in html and 'location.replace' in html
login(True)
_,_,html=request('spotify/track/btn123')
assert 'id="create-short-url"' in html and 'name="nonce" value="test-nonce"' in html and 'id="launch"' in html
assert 'location.replace' not in html, 'no automatic opening while a signed-in user can create a link'
assert "form-action 'self'" in request('spotify/track/btn123')[1]['Content-Security-Policy']
assert state()['rows']==before['rows']
assert request('spotify/track/btn123',{'hmm_open':'create'})[0]==403
assert request('spotify/track/btn123',{'hmm_open':'other','nonce':'test-nonce'})[0]==405
assert request('spotify/track/btn123',method='PUT')[0]==405
assert state()['rows']==before['rows']
login(False)
assert request('spotify/track/btn123',{'hmm_open':'create','nonce':'test-nonce'})[0]==403
assert state()['rows']==before['rows']
login(True)
status,_,html=request('spotify/track/btn123',{'hmm_open':'create','nonce':'test-nonce'})
assert status==200 and 'id="short-url"' in html and 'id="create-short-url"' not in html,html
added=set(state()['rows'])-set(before['rows']);assert len(added)==1
key=added.pop();assert state()['rows'][key]['url']==BASE+'spotify/track/btn123'
# /shop/o/555 and /shop/555 open the same single destination: one short link, shared statistics.
status,_,html=request('shop/o/555',{'hmm_open':'create','nonce':'test-nonce'})
assert status==200 and 'id="short-url"' in html,html
row=[r for r in state()['rows'].values() if r['url'].startswith(BASE+'shop')];assert [r['url'] for r in row]==[BASE+'shop/555'],row
_,_,html=request('shop/555');assert 'id="create-short-url"' not in html and 'id="short-url"' in html
status,_,html=request('shop/555/7',{'hmm_open':'create','nonce':'test-nonce'})
assert status==200 and 'id="short-url"' in html and BASE+'shop/555/7' in [r['url'] for r in state()['rows'].values()]
# Creating twice does not add a second row.
n=len(state()['rows']);request('shop/o/555',{'hmm_open':'create','nonce':'test-nonce'});assert len(state()['rows'])==n
login(False)
# Automatic creation from a nested route works when it is visited first (previously rejected).
assert 'Automatic creation settings saved.' in configure({'operation':'auto','auto_create':'1','nonce':'test-nonce'})[2]
status,_,html=request('shop/o/556');assert status==200 and 'id="short-url"' in html,html
assert BASE+'shop/556' in [r['url'] for r in state()['rows'].values()]
assert 'Automatic creation settings saved.' in configure({'operation':'auto','nonce':'test-nonce'})[2]
print('Create-link button checks passed: signed-in only, nonce, no auto-open, shared identity for nested routes, automatic creation from nested routes.')

# Optional delay: an interstitial page that opens the app after a countdown.
before=state()['options']
assert configure({'operation':'opening','delay':'3'})[0]==403 and state()['options']==before
for bad in ['-1','31','x','2.5']:
    html=configure({'operation':'opening','delay':bad,'nonce':'test-nonce'})[2]
    assert 'Not saved:' in html and state()['options']==before,bad
assert 'Opening settings saved.' in configure({'operation':'opening','delay':'3','nonce':'test-nonce'})[2]
admin_html=req('http://127.0.0.1:18974/__test/admin')[2];assert 'name="delay"' in admin_html and 'value="3"' in admin_html
_,_,html=request('spotify/track/delay1')
assert 'id="countdown"' in html and 'data-delay="3"' in html and 'id="stay"' in html and 'location.replace' in html and 'id="create-short-url"' not in html
_,_,html=request('shop/555/7');assert 'id="countdown"' not in html,'choice pages never open by themselves'
login(True)
_,_,html=request('spotify/track/delay2')
assert 'id="countdown"' in html and 'id="create-short-url"' in html and 'location.replace' in html,'signed-in: countdown plus button'
login(False)
assert 'Opening settings saved.' in configure({'operation':'opening','delay':'0','nonce':'test-nonce'})[2]
_,_,html=request('spotify/track/delay1')
assert 'id="countdown"' not in html and 'location.replace' in html
print('Opening delay checks passed: admin nonce and validation, countdown with stay link, choice pages untouched, zero opens immediately.')

# The button after the linked short link was deleted (stale link): no confusing errors.
def delete(keyword):req('http://127.0.0.1:18974/__test/delete',{'keyword':keyword},'POST')
def insert(url,keyword):req('http://127.0.0.1:18974/__test/insert',{'url':url,'keyword':keyword},'POST')
def short_of(html):
    m=__import__('re').search(r'id="short-url" readonly value="([^"]+)"',html);return m and m[1]
login(True)
_,_,html=request('spotify/track/stale',{'hmm_open':'create','nonce':'test-nonce'})
first=short_of(html);assert first,html
delete(first.rsplit('/',1)[1]);insert('https://example.org/filler','filler')  # the test stub would otherwise reuse the deleted keyword
_,_,html=request('spotify/track/stale');assert 'id="create-short-url"' in html and not short_of(html)
n=len(state()['rows'])
_,_,html=request('spotify/track/stale',{'hmm_open':'create','nonce':'test-nonce'})
second=short_of(html);assert second and second!=first and len(state()['rows'])==n+1,html
assert 'Select a linked short URL' not in html
# Stale link plus one existing short link: the button links it instead of creating another.
delete(second.rsplit('/',1)[1]);insert(BASE+'spotify/track/stale','manual')
n=len(state()['rows'])
_,_,html=request('spotify/track/stale')
assert 'id="create-short-url"' in html and 'manual' in html,'button explains it links the existing short link'
_,_,html=request('spotify/track/stale',{'hmm_open':'create','nonce':'test-nonce'})
assert short_of(html)==BASE+'manual' and len(state()['rows'])==n,html
# Several existing short links: a plain explanation naming them, nothing created.
insert(BASE+'spotify/track/multi','dup1');insert(BASE+'_/spotify:track:multi','dup2')
n=len(state()['rows'])
_,_,html=request('spotify/track/multi',{'hmm_open':'create','nonce':'test-nonce'})
assert 'dup1' in html and 'dup2' in html and 'Linked short URLs' in html and len(state()['rows'])==n and not short_of(html),html
assert 'id="create-short-url"' not in html
login(False)
print('Stale and duplicate short link checks passed: recreate after deletion, link a single existing link, explain several links.')
