<?php
declare(strict_types=1);
namespace HmmOpen;
use InvalidArgumentException;

/** Restricted, bidirectional templates. No executable code or user-supplied regex. */
final class Templates
{
    public static function presets(): array
    {
        return [
            'obsidian' => ['label'=>'Obsidian', 'path'=>'{vault}[/{file...}]', 'uri'=>'obsidian://open?vault={vault}[&file={file}]', 'constraints'=>[]],
            'vscode' => ['label'=>'VS Code', 'path'=>'{path...}', 'uri'=>'vscode://file/{path...}', 'constraints'=>['path'=>'file_path']],
            'spotify' => ['label'=>'Spotify', 'path'=>'{type}/{id}', 'uri'=>'spotify:{type}:{id}', 'constraints'=>['type'=>['track','album','artist','playlist','episode','show'], 'id'=>'alphanumeric']],
        ];
    }

    private static function tokens(string $template): array
    {
        if ($template === '' || strlen($template)>2048 || preg_match('/[\x00-\x20\x7f]/', $template)) throw new InvalidArgumentException('Templates must be non-empty, without spaces, and at most 2048 bytes.');
        $pos=0;
        $out=self::parse($template,$pos,0);
        if ($pos!==strlen($template)) throw new InvalidArgumentException('Invalid template syntax: unbalanced ].');
        return $out;
    }

    /** Literals, {name}/{name...} placeholders and [optional] blocks. A block may end in one nested block. */
    private static function parse(string $s,int &$pos,int $depth): array
    {
        $out=[]; $literal='';
        $flush=static function() use(&$out,&$literal): void { if ($literal!=='') { $out[]=['kind'=>'literal','text'=>$literal]; $literal=''; } };
        while ($pos<strlen($s)) {
            $c=$s[$pos];
            if ($c===']') {
                if ($depth===0) break;
                $flush();
                return $out;
            }
            if ($c==='[') {
                $flush();
                $pos++;
                $children=self::parse($s,$pos,$depth+1);
                if (($s[$pos]??'')!==']') throw new InvalidArgumentException('Invalid template syntax: unbalanced [.');
                $pos++;
                $values=array_filter($children, static fn($t)=>$t['kind']==='value');
                $nested=array_keys(array_filter($children, static fn($t)=>$t['kind']==='optional'));
                if (count($values)!==1 || count($nested)>1 || ($nested && $nested[0]!==count($children)-1)) {
                    throw new InvalidArgumentException('Each optional block must contain exactly one placeholder, optionally followed by one nested block at its end, as in [/{a}[/{b}]].');
                }
                $out[]=['kind'=>'optional','children'=>$children];
                continue;
            }
            if ($c==='{') {
                if (!preg_match('/\G\{([a-zA-Z][a-zA-Z0-9_]*)(\.\.\.)?\}/',$s,$m,0,$pos)) throw new InvalidArgumentException('Invalid template syntax. Use {name}, {name...}, or [/{name}].');
                $flush();
                $out[]=['kind'=>'value','name'=>$m[1],'multi'=>isset($m[2]) && $m[2]!==''];
                $pos+=strlen($m[0]);
                continue;
            }
            if ($c==='}') throw new InvalidArgumentException('Invalid template syntax. Use {name}, {name...}, or [/{name}].');
            $literal.=$c;
            $pos++;
        }
        if ($depth>0) throw new InvalidArgumentException('Invalid template syntax: unbalanced [.');
        $flush();
        return $out;
    }

    private static function fields(array $tokens, bool $optional=false): array
    {
        $fields=[];
        foreach ($tokens as $t) {
            $new=$t['kind']==='optional' ? self::fields($t['children'],true) : ($t['kind']==='value' ? [$t['name']=>['optional'=>$optional,'multi'=>$t['multi']]] : []);
            if (array_intersect_key($fields,$new)) throw new InvalidArgumentException('Use each placeholder only once in each template.');
            $fields += $new;
        }
        return $fields;
    }

    /** One definition in its canonical form; a legacy single 'uri' becomes one target. */
    public static function normalize(array $d): array
    {
        $label=is_string($d['label']??null) ? $d['label'] : '';
        $targets=[];
        if (isset($d['targets']) && is_array($d['targets'])) {
            foreach ($d['targets'] as $t) {
                if (!is_array($t)) throw new InvalidArgumentException('Invalid target.');
                $targets[]=['label'=>is_string($t['label']??null) ? $t['label'] : '', 'uri'=>is_string($t['uri']??null) ? $t['uri'] : ''];
            }
        } elseif (isset($d['uri'])) {
            $own=is_string($d['target_label']??null) && trim($d['target_label'])!=='' ? $d['target_label'] : $label;
            $targets[]=['label'=>$own, 'uri'=>is_string($d['uri']) ? $d['uri'] : ''];
        }
        return ['label'=>$label, 'path'=>is_string($d['path']??null) ? $d['path'] : '', 'constraints'=>$d['constraints']??[], 'targets'=>$targets];
    }

    /** Storage format: single-target apps keep the legacy 'uri' field (readable by 0.9.0). */
    public static function store(array $n): array
    {
        if (count($n['targets'])===1) {
            $t=$n['targets'][0];
            // 0.9.0 ignores target_label; it keeps the label when a second target is added later.
            return ['label'=>$n['label'], 'path'=>$n['path'], 'uri'=>$t['uri'], 'constraints'=>$n['constraints']]
                + (trim($t['label'])!=='' && trim($t['label'])!==$n['label'] ? ['target_label'=>trim($t['label'])] : []);
        }
        return ['label'=>$n['label'], 'path'=>$n['path'], 'targets'=>array_values($n['targets']), 'constraints'=>$n['constraints']];
    }

    /** Validate one URI template; returns its tokens, fields, scheme and (for https) fixed origin. */
    private static function compileTarget(string $uri): array
    {
        if (trim($uri)==='') throw new InvalidArgumentException('Each app needs a label, path template and URI template.');
        if (!preg_match('/^([a-z][a-z0-9+.-]*):/',$uri,$m) || in_array($m[1],['javascript','data','vbscript','file','http','about','chrome','app-links'],true)) throw new InvalidArgumentException('Use an allowed, fixed app scheme in the URI template. Web addresses must use https.');
        $origin=null;
        if ($m[1]==='https') {
            // Web templates are only safe with a fixed host: they can never redirect elsewhere.
            if (!preg_match('#^https://((?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63})(:[0-9]{1,5})?/#D',$uri,$hm)) throw new InvalidArgumentException('An https URI template needs a fixed, lowercase host followed by a path, for example https://www.example.com/item/{id}.html.');
            $origin='https://'.$hm[1].($hm[2]??'');
        }
        if (preg_match('/\}\{/', $uri)) throw new InvalidArgumentException('Separate URI placeholders with a delimiter.');
        $queryParts=explode('?', $uri,2);
        if (str_contains($queryParts[0],'[') || str_contains($queryParts[0],']')) throw new InvalidArgumentException('Optional URI blocks are supported only for query parameters.');
        if (isset($queryParts[1])) {
            if (str_contains($queryParts[1],'...') || str_contains($queryParts[1],'#') || str_contains($queryParts[1],'?')) throw new InvalidArgumentException('Use scalar placeholders in URI query values, without fragments.');
            $query=preg_replace('/\[(&[a-zA-Z0-9_-]+=\{[a-zA-Z][a-zA-Z0-9_]*\})\]/','$1',$queryParts[1]);
            $keys=[];
            foreach (explode('&',$query) as $pair) {
                if (!preg_match('/^([a-zA-Z0-9_-]+)=(?:\{[a-zA-Z][a-zA-Z0-9_]*\}|[a-zA-Z0-9%_.~-]*)$/D',$pair,$qm) || isset($keys[$qm[1]])) throw new InvalidArgumentException('Query parameters need unique fixed keys and one placeholder or literal value. Optional parameters use [&key={name}].');
                $keys[$qm[1]]=true;
            }
        }
        $tokens=self::tokens($uri);
        $fields=self::fields($tokens);
        foreach (array_keys($fields) as $name) if (strlen($name)>32) throw new InvalidArgumentException('Placeholder names must be at most 32 characters.');
        return ['tokens'=>$tokens,'fields'=>$fields,'scheme'=>$m[1],'origin'=>$origin];
    }

    public static function compile(array $definitions): array
    {
        if (!$definitions || count($definitions)>50) throw new InvalidArgumentException('Configure between 1 and 50 apps.');
        $apps=[];
        foreach ($definitions as $key=>$raw) {
            if (!is_string($key) || !preg_match('/^[a-z][a-z0-9_-]{0,39}$/D',$key) || !is_array($raw)) throw new InvalidArgumentException('App keys must start with a letter and contain only lowercase letters, numbers, underscores or hyphens.');
            $d=self::normalize($raw);
            if (trim($d['label'])==='' || trim($d['path'])==='' || !$d['targets']) throw new InvalidArgumentException('Each app needs a label, path template and URI template.');
            if (strlen($d['label'])>100) throw new InvalidArgumentException('App labels must be at most 100 bytes.');
            if (count($d['targets'])>10) throw new InvalidArgumentException('Use at most 10 targets per app.');
            if (strpbrk($d['path'],'?#\\')!==false || str_starts_with($d['path'],'/') || str_ends_with($d['path'],'/')) throw new InvalidArgumentException('Path templates are relative paths without queries or fragments.');
            // Keep path matching unambiguous: whole segments, one optional block at the
            // end (which may nest the next one: [/{a}[/{b}]]), and a multi-segment
            // placeholder only at the very end.
            $path=self::tokens($d['path']);
            self::checkPath($d['path'],$path);
            $pf=self::fields($path);
            foreach (array_keys($pf) as $name) if (strlen($name)>32) throw new InvalidArgumentException('Placeholder names must be at most 32 characters.');
            if (!$pf) throw new InvalidArgumentException('Both templates must contain the same placeholders.');
            if (count($pf)>16) throw new InvalidArgumentException('Use at most 16 placeholders per app.');
            $several=count($d['targets'])>1;
            $targets=[]; $labels=[]; $exact=!$several;
            foreach ($d['targets'] as $t) {
                $c=self::compileTarget($t['uri']);
                $uf=$c['fields'];
                if (array_diff_key($uf,$pf)) throw new InvalidArgumentException($several ? 'A target may only use placeholders from the path template.' : 'Both templates must contain the same placeholders.');
                if (!$several) {
                    // One target that uses every path placeholder: today's single-destination app.
                    if (array_diff_key($pf,$uf)) $exact=false;
                    else foreach ($pf as $name=>$f) if ($f['optional']!==$uf[$name]['optional']) throw new InvalidArgumentException('Optional placeholders must be optional in both templates.');
                } else {
                    $label=trim($t['label']);
                    if ($label==='' || strlen($label)>100) throw new InvalidArgumentException('Each target needs a label of at most 100 bytes.');
                    if (isset($labels[$label])) throw new InvalidArgumentException('Each target label must be unique within the app.');
                    $labels[$label]=true;
                }
                $targets[]=['label'=>$several ? trim($t['label']) : $d['label'], 'uri'=>$t['uri']]+$c;
            }
            // Route identity for several targets, or one target that ignores part of the path.
            $multi=!$exact;
            $constraints=$d['constraints'];
            if (!is_array($constraints) || array_diff_key($constraints,$pf)) throw new InvalidArgumentException('Constraints must refer to existing placeholders.');
            foreach ($constraints as $rule) {
                if (is_array($rule)) {
                    if (!$rule || count($rule)>100) throw new InvalidArgumentException('Allowed values must be a non-empty list of at most 100 strings.');
                    foreach ($rule as $v) if (!is_string($v) || $v==='') throw new InvalidArgumentException('Allowed values must be non-empty strings.');
                } elseif (!in_array($rule,['alphanumeric','numeric','file_path'],true)) throw new InvalidArgumentException('Constraint must be an allowed-values list, alphanumeric, numeric, or file_path.');
            }
            $values=static function(string $input) use($path,$constraints): array {
                $values=self::match($path,$input,false);
                if ($values===null) throw new InvalidArgumentException('The link does not match this app’s path template.');
                self::check($values,$constraints);
                return $values;
            };
            $render=static function(array $values) use($targets): array {
                $out=[];
                foreach ($targets as $t) {
                    // A target is visible only when all its required placeholders have values.
                    $required=array_keys(array_filter($t['fields'], static fn($f)=>!$f['optional']));
                    if (array_diff($required,array_keys($values))) continue;
                    $out[]=['label'=>$t['label'],'uri'=>self::render($t['tokens'],$values)];
                }
                return $out;
            };
            $first=$targets[0];
            $apps[$key]=['label'=>$d['label'],'scheme'=>$first['scheme'],'origin'=>$first['origin'],'pattern'=>$key.'/'.$d['path'],'path_template'=>$d['path'],'uri_template'=>$first['uri'],'constraints'=>$constraints,
                'targets'=>array_map(static fn($t)=>['label'=>$t['label'],'uri_template'=>$t['uri'],'scheme'=>$t['scheme'],'origin'=>$t['origin']],$targets),
                'schemes'=>array_values(array_unique(array_column($targets,'scheme'))),
                'multi'=>$multi,
                'values'=>$values,
                'render'=>$render,
                'canonical'=>static fn(array $values): string => self::render($path,$values),
                'decode'=>static function(string $input) use($values,$render): string {
                    $visible=$render($values($input));
                    if (!$visible) throw new InvalidArgumentException('The link does not match this app’s path template.');
                    return $visible[0]['uri'];
                },
                'encode'=>static function(string $input) use($path,$targets,$constraints): ?string {
                    foreach ($targets as $t) {
                        $values=self::match($t['tokens'],$input,true);
                        if ($values===null) continue;
                        self::check($values,$constraints);
                        try { $result=self::render($path,$values); }
                        catch (InvalidArgumentException $e) { continue; } // Partial: a required path value is missing.
                        if (self::match($path,$result,false)==$values) return $result;
                    }
                    return null;
                },
                'web_match'=>static function(string $input) use($targets,$constraints): bool {
                    foreach ($targets as $t) {
                        if ($t['scheme']!=='https' || strpos($input,$t['origin'].'/')!==0) continue;
                        try {
                            $values=self::match($t['tokens'],$input,true);
                            if ($values===null) continue;
                            self::check($values,$constraints);
                            return true;
                        } catch (InvalidArgumentException $e) { continue; }
                    }
                    return false;
                }];
        }
        return $apps;
    }

    private static function checkPath(string $template,array $tokens): void
    {
        $error='Use whole path segments, with {name...} only at the end and optional segments only at the end, nested as in {a}[/{b}[/{c}]].';
        $segment='(?:[A-Za-z0-9_~-]+|\{[a-zA-Z][a-zA-Z0-9_]*\})';
        $tail='\{[a-zA-Z][a-zA-Z0-9_]*\.\.\.\}';
        $required=explode('[',$template,2)[0];
        if (!preg_match('#^(?:'.$segment.'/)*(?:'.$segment.'|'.$tail.')$#D',$required)) throw new InvalidArgumentException($error);
        $last=end($tokens);
        $optional=array_filter($tokens, static fn($t)=>$t['kind']==='optional');
        if (!$optional) return;
        if (count($optional)>1 || $last['kind']!=='optional' || str_ends_with($required,'...}')) throw new InvalidArgumentException($error);
        // Each block is exactly "/" + one placeholder, then optionally the next block.
        for ($block=$last; $block!==null; ) {
            $c=$block['children'];
            if (count($c)<2 || $c[0]['kind']!=='literal' || $c[0]['text']!=='/' || $c[1]['kind']!=='value' || count($c)>3) throw new InvalidArgumentException($error);
            $block=$c[2]??null;
            if ($block!==null && $c[1]['multi']) throw new InvalidArgumentException('A multi-segment placeholder must be last.');
        }
    }

    private static function check(array $values,array $constraints): void
    {
        foreach ($constraints as $key=>$rule) {
            if (!isset($values[$key])) continue;
            $v=$values[$key];
            $valid=match (true) {
                is_array($rule) => in_array($v,$rule,true),
                $rule==='alphanumeric' => (bool)preg_match('/^[A-Za-z0-9]+$/D',$v),
                $rule==='numeric' => (bool)preg_match('/^[0-9]+$/D',$v),
                default => !str_starts_with($v,'@'),
            };
            if (!$valid) throw new InvalidArgumentException('Invalid value for '.$key.'.');
        }
    }

    private static function regex(array $tokens, bool $uri): string
    {
        $regex='';
        foreach ($tokens as $t) {
            if ($t['kind']==='literal') $regex.=preg_quote($t['text'],'~');
            elseif ($t['kind']==='optional') $regex.='(?:'.self::regex($t['children'],$uri).')?';
            else $regex.='(?P<'.$t['name'].'>'.($t['multi'] ? '[^?#&]+?' : ($uri ? '[^/:?&#=]+?' : '[^/]+?')).')';
        }
        return $regex;
    }

    private static function match(array $tokens,string $input,bool $uri): ?array
    {
        // Query order is immaterial, but duplicate or additional parameters must never be dropped.
        $template=self::renderSkeleton($tokens);
        if ($uri && str_contains($template,'?') && str_contains($input,'?')) {
            [$head,$query]=explode('?',$input,2);
            if (str_contains($query,'#')) return null;
            $pairs=[];
            foreach (explode('&',$query) as $pair) {
                $kv=explode('=',$pair,2); $key=urldecode($kv[0]);
                if (count($kv)!==2 || isset($pairs[$key])) return null;
                $pairs[$key]=$kv[1];
            }
            $order=[];
            foreach (explode('&',explode('?',$template,2)[1]) as $pair) $order[]=explode('=',$pair,2)[0];
            if (array_diff(array_keys($pairs),$order)) return null;
            $sorted=[];
            foreach ($order as $key) if (isset($pairs[$key])) $sorted[]=$key.'='.str_replace('+','%20',$pairs[$key]);
            $input=$head.'?'.implode('&',$sorted);
        }
        if (!preg_match('~^'.self::regex($tokens,$uri).'$~D',$input,$m,PREG_UNMATCHED_AS_NULL)) return null;
        $values=[];
        foreach (self::fields($tokens) as $name=>$field) {
            if ($m[$name]===null) continue;
            $raw=$m[$name];
            if (preg_match('/%(?![0-9a-f]{2})/i',$raw)) throw new InvalidArgumentException('Invalid URL encoding.');
            // URI scalar values may contain a path encoded as %2F. Path segments may not.
            if (!$uri) self::safePath($raw,$field['multi']);
            $value=rawurldecode($raw);
            if (preg_match('/[\x00-\x1f\x7f]/',$value)) throw new InvalidArgumentException('Invalid control character.');
            $values[$name]=$value;
        }
        return $values;
    }

    private static function safePath(string $raw,bool $multi): void
    {
        foreach ($multi ? explode('/',$raw) : [$raw] as $part) {
            $v=rawurldecode($part);
            if ($v==='' || $v==='.' || $v==='..' || strpbrk($v,'/\\')!==false) throw new InvalidArgumentException('Invalid path segment.');
        }
    }

    private static function renderSkeleton(array $tokens): string
    {
        $s=''; foreach ($tokens as $t) $s.=$t['kind']==='literal'?$t['text']:($t['kind']==='optional'?self::renderSkeleton($t['children']):'VALUE'); return $s;
    }

    private static function render(array $tokens,array $values): string
    {
        $out='';
        foreach ($tokens as $t) {
            if ($t['kind']==='literal') $out.=$t['text'];
            elseif ($t['kind']==='optional') {
                // A block needs its own placeholder; a nested block decides for itself.
                $own=array_filter(self::fields($t['children']), static fn($f)=>!$f['optional']);
                if (!array_diff_key($own,$values)) $out.=self::render($t['children'],$values);
            } else {
                $value=$values[$t['name']]??null;
                if ($value===null) throw new InvalidArgumentException('Missing template value.');
                $out.=$t['multi'] ? str_replace('%3A',':',implode('/',array_map('rawurlencode',explode('/',$value)))) : rawurlencode($value);
            }
        }
        return $out;
    }
}
