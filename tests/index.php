<?php
declare(strict_types=1);
ob_start();
$source = dirname(__DIR__);
$testdir = realpath(sys_get_temp_dir()) . '/fc-index-test-' . bin2hex(random_bytes(6));
if (!mkdir($testdir,0700)) throw new RuntimeException('Unable to create fixture.');
$base=$testdir.'/www/_commentaires';
mkdir($base.'/mastodon',0700,true);
foreach (['lib.php','securite.php','discussion-index.php','mastodon/thread.php'] as $file) {
    if (!copy($source.'/'.$file,$base.'/'.$file)) throw new RuntimeException('Missing source: '.$file);
}
copy($source.'/config.example.php',$base.'/config.php');
$_SERVER['DOCUMENT_ROOT']=$testdir.'/www';
require $base.'/discussion-index.php';
if (fc_index_directory(true)!==null) throw new RuntimeException('Missing optional directory must permit fallback.');
mkdir($testdir.'/_commentaires-index-private',0700);
$dir=fc_index_directory();
function removeFixture(string $p): void {
    if (is_dir($p) && !is_link($p)) { foreach (scandir($p) as $f) if ($f!=='.' && $f!=='..') removeFixture($p.'/'.$f); rmdir($p); }
    else unlink($p);
}
function check(bool $ok,string $label): void { if (!$ok) throw new RuntimeException('FAIL '.$label); echo 'PASS '.$label."\n"; }
function entry(string $id,string $url='https://example.com/ancien/'): array { return ['id'=>$id,'urls'=>[$url],'date'=>'2024-01-01T00:00:00Z']; }
function pages(array &$ids, int &$calls): callable { return static function(?string $cursor) use (&$ids,&$calls):array { $calls++; $pos=$cursor===null?0:array_search($cursor,$ids,true)+1; $rows=array_slice($ids,$pos,2); return ['entries'=>array_map(fn($id)=>entry($id),$rows),'markers'=>$rows,'next'=>count($rows)?end($rows):null,'count'=>count($rows)]; }; }
try {
 $ids=['6','5','4','3','2','1']; $calls=0; $get=pages($ids,$calls); $s=fc_index_new_state();
 fc_index_scan($s,$get,2,100,microtime(true)+10);
 check(count($s['entries'])===4 && $s['backfill']==='3' && !$s['ever_complete'],'bootstrap bounded and resumable');
 fc_index_scan($s,$get,3,200,microtime(true)+10);
 check(count($s['entries'])===6 && $s['ever_complete'],'historical backfill completed');
 $ids=['12','11','10','9','8','7','6','5','4','3','2','1'];
 fc_index_scan($s,$get,2,300,microtime(true)+10);
 check($s['pending']!==null && $s['head']==='6' && count($s['entries'])===10,'large new batch checkpoints without skipping old anchor');
 fc_index_scan($s,$get,3,400,microtime(true)+10);
 check($s['head']==='12' && $s['pending']===null && count($s['entries'])===12,'incremental catch-up keeps all references');
 $ids=['12','11','10','9']; // old entries disappear from feed, not from local history
 fc_index_scan($s,$get,3,400+FC_INDEX_RESCAN,microtime(true)+10);
 check(count($s['entries'])===12 && $s['ever_complete'],'weekly sweep never removes entries by age');
 fc_index_apply($s,['entries'=>[['id'=>'1','urls'=>[],'date'=>'']]]);
 check(!isset($s['entries']['1']),'observed edit or nonpublic root removes association');
 $s['last_refresh']=time(); $s['author']='123'; fc_index_save($dir,'mastodon',$s);
 $b=fc_index_new_state(); $b['entries']['at://did:plc:x/app.bsky.feed.post/old']=['urls'=>['https://example.com/ancien/'],'date'=>'2020-01-01']; fc_index_save($dir,'atproto',$b);
 check(count(fc_index_snapshot($dir,'mastodon')['entries'])===11 && count(fc_index_snapshot($dir,'atproto')['entries'])===1,'one JSON preserves both network states');
 $called=0; [$warm,$examined,$err,$mode]=fc_index_refresh('mastodon',function()use(&$called){$called++;throw new RuntimeException();},25,microtime(true)+10);
 check($mode==='warm' && $called===0 && $examined===0,'warm index makes no feed requests');
 $busy=fc_index_lock($dir.'/mastodon.lock',LOCK_EX); $s['last_refresh']=0; fc_index_save($dir,'mastodon',$s);
 [$warm,$examined,$err,$mode]=fc_index_refresh('mastodon',function(){throw new RuntimeException('must not fetch');},25,microtime(true)+10);
 check($mode==='busy' && count($warm['entries'])===11,'concurrent refresh uses previous snapshot'); flock($busy,LOCK_UN); fclose($busy);
 [$old,$examined,$err,$mode]=fc_index_refresh('mastodon',function(){throw new RuntimeException('simulated outage');},25,microtime(true)+10);
 check($err && count($old['entries'])===11,'outage preserves existing archive');
 $old['last_refresh']=0; fc_index_save($dir,'mastodon',$old);
 [$conflict,$examined,$err,$mode]=fc_index_refresh('mastodon',function(){throw new RuntimeException('identity changed',409);},25,microtime(true)+10);
 check($err && count($conflict['entries'])===11 && fc_index_refs($conflict,'https://example.com/ancien/')===[],'identity change hides old references without deleting them');
 check((fileperms($dir.'/index.json')&0777)===0600,'index permissions 0600');
 $m=['id'=>'123','url'=>'https://mastodon.social/@votre_compte/123','account'=>['username'=>'votre_compte','acct'=>'votre_compte','url'=>'https://mastodon.social/@votre_compte'],'visibility'=>'public','content'=>'<a href="https://example.com/ancien/?utm_source=test">Article</a>'];
 check(fc_index_mastodon_entry($m)['urls']===['https://example.com/ancien/'],'Mastodon URL normalization');
 $m['visibility']='unlisted'; check(fc_index_mastodon_entry($m)['urls']===[],'unlisted root excluded');
 $m['visibility']='public'; $m['in_reply_to_id']='33'; check(fc_index_mastodon_entry($m)===null,'reply is not a new root');
 $post=['uri'=>'at://did:plc:x/app.bsky.feed.post/abc','author'=>['did'=>'did:plc:x'],'record'=>['text'=>'Voir https://example.com/ancien/.']];
 check(fc_index_bsky_entry(['post'=>$post],'did:plc:x')['urls']===['https://example.com/ancien/'],'ATProto text URL normalization');
 check(fc_index_bsky_entry(['post'=>$post,'reason'=>['$type'=>'app.bsky.feed.defs#reasonRepost']],'did:plc:x')===null,'ATProto repost excluded');
 $post['record']['reply']=['root'=>[]]; check(fc_index_bsky_entry(['post'=>$post],'did:plc:x')===null,'ATProto reply excluded as root');
 // Exercise the real Mastodon loader with live-root/context fixtures.
 $src=file_get_contents($base.'/mastodon/thread.php'); $prefix=substr($src,0,strpos($src,"if (\$_SERVER['REQUEST_METHOD'] !== 'POST')"));
 $temp=$base.'/mastodon/.test-loader.php'; file_put_contents($temp,$prefix); require $temp; unlink($temp);
 $s=fc_index_new_state(); $s['last_refresh']=time(); $s['complete']=true; $s['ever_complete']=true; $s['entries']=['123'=>['urls'=>['https://example.com/ancien/'],'date'=>'2024-01-01'], '124'=>['urls'=>['https://example.com/ancien/'],'date'=>'2026-01-01'], '125'=>['urls'=>['https://example.com/ancien/'],'date'=>'2025-01-01']]; fc_index_save($dir,'mastodon',$s);
 $calls=[]; $get=function($path)use(&$calls){$calls[]=$path; preg_match('~statuses/(\d+)(/context)?~',$path,$match); $id=$match[1]; if($id==='125') throw new RuntimeException('deleted',404); if(!empty($match[2])) return ['descendants'=>[['id'=>'200','visibility'=>'public'],['id'=>'201','visibility'=>'unlisted'],['id'=>$id.'9','visibility'=>'public']]];return ['id'=>$id,'url'=>'https://mastodon.social/@votre_compte/'.$id,'account'=>['username'=>'votre_compte','acct'=>'votre_compte','url'=>'https://mastodon.social/@votre_compte'],'visibility'=>'public','content'=>'<a href="https://example.com/ancien/">Article</a>'];};
 $result=loadIndexedDiscussions('https://example.com/ancien/',$get);
 check($result['examined']===0 && count($calls)===5 && $result['matched']===2 && $result['root']['id']==='124','old article uses only direct root/context requests');
 check(count($result['context']['descendants'])===3 && !$result['partial'],'deduplication, deleted root and discreet replies filtered');
 $replies=$result['context']['descendants'];
 file_put_contents($dir.'/moderation.json',json_encode(['mastodon'=>['200']]));
 check(count(fc_filter_moderated_replies($replies,$dir))===2,'individual moderation removes only selected reply');
 unlink($dir.'/moderation.json');
 check(fc_filter_moderated_replies($replies,$dir)===$replies,'absent policy restores replies');
 file_put_contents($dir.'/moderation.json','not JSON');
 $rejected=false; try {fc_filter_moderated_replies($replies,$dir);} catch(JsonException $e){$rejected=true;}
 check($rejected,'invalid policy fails closed');
 $index=fc_index_read($dir); $index['owner']='other-installation';
 file_put_contents($dir.'/index.json',json_encode($index));
 $rejected=false; try {fc_index_read($dir);} catch(RuntimeException $e){$rejected=true;}
 check($rejected,'index belonging to another configuration rejected');
 echo "All PHP index fixtures passed.\n";
} finally { removeFixture($testdir); }
