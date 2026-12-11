<?php
/**
 * Checks sports layouts, nested fields, validation, visibility, and public API behavior.
 *
 * Builds temporary sports registry/layout fixtures, calls projection helpers, and invokes the
 * public endpoint in a PHP subprocess.
 *
 * Run from www: php admin/test/test-sports-api.php
 * A successful run prints a pass message; failed assertions exit with an error.
 */
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
$dir=sys_get_temp_dir().'/sports-api-test-'.bin2hex(random_bytes(6));mkdir($dir,0700);putenv('APP_STORAGE_DIR='.$dir);
require_once __DIR__ . '/../plugin/odds-api/includes/sports-api.php';
require_once __DIR__ . '/../includes/admin-permissions.php';
$count=0;
function check(bool $ok,string $message):void{global $count;if(!$ok)throw new RuntimeException($message);$count++;}
function rejects(callable $fn,string $message):void{try{$fn();}catch(InvalidArgumentException $e){check(true,$message);return;}throw new RuntimeException($message);}
function field(string $id,string $path,string $role='data'):array{return ['id'=>$id,'type'=>'field','path'=>$path,'label'=>$id,'role'=>$role,'visible'=>true,'format'=>'text','fallback'=>''];}
function loop(string $id,string $path,array $children):array{return ['id'=>$id,'type'=>'loop','path'=>$path,'label'=>$id,'visible'=>true,'columns'=>3,'children'=>$children];}
try{
    $legacy=odds_api_iframe();$migrated=sports_api_get(1);
    check($legacy['id']===$migrated['id']&&$legacy['title']===$migrated['title']&&$legacy['markets']===$migrated['markets'],'Migration preserves identity and settings');
    check(count($migrated['layout_config'])===count($legacy['blocks']['event_fields'])+1,'Migration preserves fields and wraps outcomes');
    sports_api_validate_layout($migrated['layout_config']);check(true,'Migrated layout validates');
    $data=json_decode('{"data":[{"title":"Game","secret":"private","bookmakers":[{"title":"1xBet","markets":[{"key":"h2h","outcomes":[{"name":"Home","price":1.5},{"name":"Away","price":2.85}]},{"key":"spreads","outcomes":[{"name":"Home","price":1.98,"point":0},{"name":"Away","price":1.94,"point":5.5}]}]}]}]}');
    $root=sports_api_root($data,'$.data');$paths=array_column(sports_api_discover($root),null,'path');
    foreach(['$.bookmakers[]','$.bookmakers[].markets[]','$.bookmakers[].markets[].outcomes[]'] as $path)check($paths[$path]['kind']==='array','Discover array '.$path);
    check(isset($paths['$.bookmakers[].markets[].outcomes[].point']),'Union discovers optional later point');
    $out='$.bookmakers[].markets[].outcomes[]';
    $layout=[field('heading','$.title','title'),loop('books','$.bookmakers[]',[field('book','$.bookmakers[].title'),loop('markets','$.bookmakers[].markets[]',[field('market','$.bookmakers[].markets[].key','description'),loop('outcomes',$out,[field('name',$out.'.name'),field('price',$out.'.price'),field('point',$out.'.point')])])])];
    $layout=sports_api_validate_layout($layout);$project=sports_api_project($root,$layout,3);$markets=$project['records'][0]['blocks'][1]['items'][0]['blocks'][1]['items'];
    check(count($markets)===2,'Nested markets repeat');check(count($markets[0]['blocks'][1]['items'][0]['blocks'])===2,'Missing h2h point skipped');check($markets[1]['blocks'][1]['items'][0]['blocks'][2]['value']===0,'Zero point retained');
    $input=['id'=>0,'name'=>'Generic layout','api_url'=>'https://example.com/feed','enabled'=>'1','root_path'=>'$.data','columns_per_row'=>3,'layout_config'=>$layout];$id=sports_api_save($input);check($id>1,'New layout independent');
    foreach(range(1,4) as $columns){$input['id']=$id;$input['columns_per_row']=$columns;sports_api_save($input);check(sports_api_get($id)['columns_per_row']===$columns,'Columns persisted '.$columns);}
    $calls=0;$transport=static function($url)use(&$calls,$data){$calls++;return $data;};$result=sports_api_output($id,'',$transport);sports_api_output($id,'',$transport);
    check($calls===1,'Cache prevents repeated remote reads');check(!str_contains(json_encode($result),'private')&&!isset($result['api_url']),'Projection excludes unused response and API URL');
    $input['layout_config']=array_reverse($layout);sports_api_save($input);check(sports_api_get($id)['layout_config'][0]['id']==='books','Order persists');
    $input['enabled']='0';sports_api_save($input);check(!sports_api_output($id,'',$transport)['enabled']&&$calls===1,'Disabled never fetches');
    $generic=json_decode('{"items":[{"name":"A","active":false,"score":0},{"name":"B"}],"odd.key":"ok"}');
    $genericLayout=[field('name','$.name','title'),field('active','$.active'),field('zero','$.score'),array_replace(field('fallback','$.missing'),['fallback'=>'Not supplied'])];
    $p=sports_api_project(sports_api_root($generic,'$.items'),$genericLayout,2);check($p['records'][0]['blocks'][1]['value']===false&&$p['records'][0]['blocks'][2]['value']===0,'Generic false/zero');check($p['records'][1]['blocks'][1]['value']==='Not supplied','Explicit fallback');
    check(sports_api_root($generic,'$["odd.key"]')==='ok','Quoted key path');
    foreach(['http://127.0.0.1/','http://[::1]/','http://169.254.169.254/','http://100.64.0.1/','http://10.0.0.1/','http://localhost/','http://2130706433/','ftp://example.com/','https://user:pass@example.com/','https://example.com:8080/','https://example.com/?key={apiKey}'] as $url)rejects(fn()=>sports_api_valid_url($url),'Reject unsafe URL');
    check($migrated['sport']==='basketball_nba','Default sport for migrated layout is basketball_nba');
    $availSports=sports_api_available_sports();check(count($availSports)>=10&&in_array('basketball_nba',array_column($availSports,'key'),true),'Available sports catalogue returns valid list');
    rejects(fn()=>sports_api_save(array_replace($input,['api_url'=>'https://api.the-odds-api.com/v4/sports/{sport}/odds/?apiKey={apiKey}','sport'=>''])),'Missing sport rejected when URL has {sport}');
    rejects(fn()=>sports_api_save(array_replace($input,['api_url'=>'https://api.the-odds-api.com/v4/sports/{sport}/odds/?apiKey={apiKey}','sport'=>'bad sport!'])),'Invalid sport key rejected');
    $inputWithSport=array_replace($input,['api_url'=>'https://api.the-odds-api.com/v4/sports/{sport}/odds/?apiKey={apiKey}','sport'=>'soccer_epl']);
    $sportLayoutId=sports_api_save($inputWithSport);check(sports_api_get($sportLayoutId)['sport']==='soccer_epl','Sport persisted in layout settings');
    rejects(fn()=>sports_api_validate_layout([field('bad',$out.'.name')]),'Missing loop parent rejected');rejects(fn()=>sports_api_save(array_replace($input,['columns_per_row'=>5])),'Invalid columns');rejects(fn()=>sports_api_validate_layout('{invalid'),'Malformed layout JSON');
    $failures=0;for($i=0;$i<2;$i++){try{sports_api_fetch('https://example.com/fail',function()use(&$failures){$failures++;throw new RuntimeException('secret upstream error');});throw new LogicException('Did not fail');}catch(RuntimeException $e){check($e->getMessage()==='API temporarily unavailable.','Sanitized error');}}check($failures===1,'Failure cache');
    check(isset($migrated['bookmakers'])&&$migrated['bookmakers']==='','Migrated layout has bookmakers string');
    $inputWithBooks=array_replace($input,['id'=>0,'api_url'=>'https://api.the-odds-api.com/v4/sports/{sport}/odds/?apiKey={apiKey}&bookmakers={bookmakers}','sport'=>'soccer_epl','bookmakers'=>'onexbet, draftkings']);
    $bookLayoutId=sports_api_save($inputWithBooks);
    check(sports_api_get($bookLayoutId)['bookmakers']==='onexbet,draftkings','Bookmakers normalized and persisted in layout settings');
    rejects(fn()=>sports_api_save(array_replace($inputWithBooks,['bookmakers'=>'bad;bookmaker'])),'Invalid bookmaker token rejected');
    odds_api_pdo()->exec("UPDATE settings SET api_key='test-key' WHERE id=1");
    $urlWithBooks=sports_api_url(sports_api_get($bookLayoutId),$inputWithBooks['api_url'],'soccer_epl');
    check(str_contains($urlWithBooks,'bookmakers=onexbet%2Cdraftkings')&&str_contains($urlWithBooks,'apiKey=test-key'),'sports_api_url interpolates layout bookmakers and apiKey');
    $inputPlain=array_replace($input,['id'=>0,'api_url'=>'https://api.the-odds-api.com/v4/sports/{sport}/odds/?apiKey={apiKey}&bookmakers={bookmakers}','sport'=>'soccer_epl','bookmakers'=>'']);
    $plainLayoutId=sports_api_save($inputPlain);
    $urlWithoutBooks=sports_api_url(sports_api_get($plainLayoutId),$inputPlain['api_url'],'soccer_epl');
    check(!str_contains($urlWithoutBooks,'bookmakers='),'sports_api_url removes dangling bookmakers param when empty');
    $dupBookId=sports_api_duplicate($bookLayoutId);$dupBook=sports_api_get($dupBookId);
    check($dupBook['bookmakers']==='onexbet,draftkings','Duplicate copies layout bookmakers');
    sports_api_delete($dupBookId);
    sports_api_delete($plainLayoutId);
    sports_api_pdo()->prepare('UPDATE iframes SET updated_at=? WHERE id=?')->execute(['2026-10-08 07:52:12',$bookLayoutId]);
    $savedAppBase = env_value('APP_BASE_PATH');
    $savedSiteBase = env_value('SITE_BASE_URL');
    putenv('APP_BASE_PATH=/bloggerist');
    putenv('SITE_BASE_URL=https://sports.example.test/frontend');
    $layoutsList=sports_api_layouts_get_all('soccer_epl');
    $foundBookLayout=array_values(array_filter($layoutsList,fn($l)=>$l['id']===$bookLayoutId))[0]??null;
    check($foundBookLayout!==null&&$foundBookLayout['bookmakers']==='onexbet,draftkings','sports_api_layouts_get_all includes bookmakers');
    $embedPath='/bloggerist/odds-api/?iframe='.$bookLayoutId;
    check($foundBookLayout['embed_url']===$embedPath,'Public layout links point to the mounted iframe');
    check(str_contains($foundBookLayout['embed_code'],'src="https://sports.example.test'.$embedPath.'"'),'Copied iframe code uses the canonical origin and mounted path');
    putenv($savedAppBase === null ? 'APP_BASE_PATH' : 'APP_BASE_PATH=' . $savedAppBase);
    putenv($savedSiteBase === null ? 'SITE_BASE_URL' : 'SITE_BASE_URL=' . $savedSiteBase);
    check($foundBookLayout['updated_at']===strtotime('2026-10-08 07:52:12 UTC'),'Legacy datetime update timestamps retain full date/time');
    check(sports_api_layout_timestamp('1791445932')===1791445932 && sports_api_layout_timestamp(null)===0,'Numeric and missing timestamps remain compatible');
    $tree=sports_api_tree();
    check(isset($tree['layouts']),'sports_api_tree returns layouts');
    $dupId=sports_api_duplicate($sportLayoutId);$dup=sports_api_get($dupId);$orig=sports_api_get($sportLayoutId);
    check($dupId!==$sportLayoutId&&$dup['title']===$orig['title'].' (copy)'&&!$dup['enabled']&&$dup['sport']===$orig['sport']&&$dup['layout_config']===$orig['layout_config']&&$dup['api_url']===$orig['api_url']&&$dup['columns_per_row']===$orig['columns_per_row']&&$dup['bookmakers']===$orig['bookmakers'],'Duplicate copies settings, starts off, original unchanged');
    sports_api_delete($dupId);try{sports_api_get($dupId);throw new LogicException('Not deleted');}catch(OutOfBoundsException $e){check(true,'Delete removes the layout');}
    check(sports_api_get($sportLayoutId)['title']===$orig['title'],'Delete leaves other layouts intact');
    sports_api_delete($bookLayoutId);
    rejects(fn()=>sports_api_delete(1),'Default layout cannot be deleted');
    $_SERVER['SCRIPT_NAME']='/admin/plugin/odds-api/sports/index.php';check(auth_route_capability()==='admin','Settings route requires admin');
    $outrightsLayout = [
        ['id'=>'l_out','type'=>'loop','path'=>'$.bookmakers[0].markets[0].outcomes[]','label'=>'Contenders','visible'=>true,'columns'=>3,'direction'=>'grid','children'=>[
            ['id'=>'c_item','type'=>'container','path'=>'','label'=>'Item','visible'=>true,'direction'=>'row','children'=>[
                ['id'=>'f_n','type'=>'field','path'=>'$.name','label'=>'Name','visible'=>true,'role'=>'data','format'=>'text','fallback'=>''],
                ['id'=>'b_p','type'=>'button','path'=>'$.price','label'=>'Odds','visible'=>true,'style'=>'gold','url'=>'','target'=>'_blank']
            ]]
        ]]
    ];
    $valOutrights = sports_api_validate_layout($outrightsLayout);
    check(count($valOutrights)===1,'Outrights layout validates with container inside loop');
    $rawFeed = json_decode('[{"sport_key":"basketball_nba_championship_winner","bookmakers":[{"markets":[{"key":"outrights","outcomes":[{"name":"Thunder","price":3.4}]}]}]}]');
    $projOutrights = sports_api_project($rawFeed,$valOutrights,1,0,'basketball_nba_championship_winner');
    $outItem = $projOutrights['records'][0]['blocks'][0]['items'][0]['blocks'][0]['blocks'];
    check($outItem[0]['value']==='Thunder'&&$outItem[1]['label']==='3.4','Outrights loop container children project relative values');
    $on=sports_category_save(['name'=>'Basketball','slug'=>'basketball','enabled'=>1]);
    $off=sports_category_save(['name'=>'Hidden sport','slug'=>'hidden','enabled'=>0]);
    $categoryLayoutIds=[];
    foreach ([['visible_on',$on,1],['visible_off',$on,0],['hidden_on',$off,1],['hidden_off',$off,0]] as [$key,$cat,$enabled]) {
        tournament_save(['sports_category_id'=>$cat['id'],'title'=>$key,'odds_sport_key'=>$key,'enabled'=>$enabled,'active'=>1]);
        $categoryLayoutIds[$key]=sports_api_save(array_replace($inputPlain,['id'=>0,'sport'=>$key,'enabled'=>'1']));
    }
    tournament_save(['sports_category_id'=>$on['id'],'title'=>'No layout','odds_sport_key'=>'visible_no_layout','enabled'=>1,'active'=>1]);
    $emptyCategory=sports_category_save(['name'=>'Without layouts','slug'=>'without_layouts','enabled'=>1]);
    tournament_save(['sports_category_id'=>$emptyCategory['id'],'title'=>'No saved layouts','odds_sport_key'=>'empty_no_layout','enabled'=>1,'active'=>1]);
    $tree=sports_api_tree();
    check(array_column($tree['layouts'],'sport')===['visible_on'],'Only category-on/tournament-on layouts are public');
    check($tree['total_categories']===2 && $tree['total_tournaments']===3 && $tree['total_layouts']===1,'Tree totals include approved tournaments without layouts');
    check(in_array('visible_no_layout',array_column($tree['categories'][0]['tournaments'],'odds_sport_key'),true),'Enabled registry tournaments appear even without a saved layout');
    check(sports_api_tree(['sport'=>'visible_no_layout'])['total_tournaments']===1,'Sport filter includes approved tournaments without layouts');
    $emptyTree=sports_api_tree(['category'=>$emptyCategory['id'],'include_empty_categories'=>true]);
    check($emptyTree['total_categories']===1 && $emptyTree['total_tournaments']===1,'Registry tournament appears in category even before a layout is saved');
    check(sports_api_tree(['category'=>'hidden'])['total_layouts']===0,'Disabled category filter cannot leak layouts');
    check(sports_api_tree(['sport'=>'visible_off'])['total_layouts']===0,'Disabled tournament filter cannot leak layouts');
    sports_registry_pdo()->exec("UPDATE sports_categories SET enabled=0 WHERE slug='basketball'");
    check(sports_api_tree()['total_layouts']===0,'Category toggle takes effect immediately');
    sports_registry_pdo()->exec("UPDATE sports_categories SET enabled=1 WHERE slug='basketball'");
    check(sports_api_tree()['total_layouts']===1,'Re-enabling restores eligible layouts');
    sports_registry_pdo()->exec("UPDATE tournaments SET active=0 WHERE odds_sport_key='visible_on'");
    check(sports_api_tree(['only_active'=>true])['total_layouts']===0,'Active-season filter also applies to flat layouts');
    check(sports_api_tree()['total_layouts']===1,'Enabled off-season tournaments remain available without active filter');
    $offLayout=sports_api_save(array_replace($inputPlain,['id'=>0,'sport'=>'visible_on','enabled'=>'0']));
    check(sports_api_tree(['only_enabled_layouts'=>true])['total_layouts']===1,'Disabled layouts excluded in public listing mode');
    $visibleLayoutId=sports_api_tree(['only_enabled_layouts'=>true])['layouts'][0]['id'];
    sports_api_pdo()->prepare('UPDATE iframes SET enabled=0 WHERE id=?')->execute([$visibleLayoutId]);
    $noLayoutsTree=sports_api_tree(['only_enabled_layouts'=>true]);
    check($noLayoutsTree['total_layouts']===0 && $noLayoutsTree['total_tournaments']===3,'Switching off layouts leaves approved registry tournaments listed');
    sports_api_pdo()->prepare('UPDATE iframes SET enabled=1 WHERE id=?')->execute([$visibleLayoutId]);
    sports_api_pdo()->prepare("UPDATE iframes SET sport='visible_on',enabled=1 WHERE id=1")->execute();
    $publicSports = static function (array $query = []): array {
        $runner = '$_SERVER["REQUEST_METHOD"] = "GET"; $_GET = ' . var_export($query, true)
            . '; require ' . var_export(dirname(__DIR__, 2) . '/odds-api/sports.php', true) . ';';
        $process = proc_open([PHP_BINARY, '-r', $runner], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $body = stream_get_contents($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        check(proc_close($process) === 0 && $error === '', 'Public sports adapter runs');
        return json_decode($body, true, 512, JSON_THROW_ON_ERROR);
    };
    $inactiveResponse = $publicSports();
    check($inactiveResponse['total_tournaments'] === 2 && $inactiveResponse['total_layouts'] === 0, 'Public API excludes inactive tournaments and their layouts by default');
    $inactiveFilter = $publicSports(['sport' => 'visible_on', 'active' => '0', 'only_active' => '0', 'all' => '1', 'include_disabled' => '1']);
    check($inactiveFilter['total_tournaments'] === 0 && $inactiveFilter['total_layouts'] === 0, 'Public query parameters cannot expose an inactive tournament');
    sports_registry_pdo()->exec("UPDATE tournaments SET active=1 WHERE odds_sport_key='visible_on'");
    $response = $publicSports(['all' => '1', 'include_disabled' => '1']);
    check(in_array(1,array_column($response['layouts'],'id'),true)&&in_array($categoryLayoutIds['visible_on'],array_column($response['layouts'],'id'),true),'Public API displays all approved tournaments and their saved layouts');
    $publicTournaments=$response['categories'][0]['tournaments'];
    check(in_array('visible_no_layout',array_column($publicTournaments,'odds_sport_key'),true),'Public API includes approved tournaments without layouts');
    $publicVisibleTournament=array_values(array_filter($publicTournaments,fn($tournament)=>$tournament['odds_sport_key']==='visible_on'))[0]??null;
    check($publicVisibleTournament!==null&&in_array(1,array_column($publicVisibleTournament['layouts'],'id'),true),'Nested API data includes all layouts for an approved tournament');
    sports_registry_pdo()->exec("UPDATE tournaments SET active=0 WHERE odds_sport_key='visible_on'");
    sports_api_pdo()->exec("UPDATE iframes SET sport='UNKNOWN_SPORT' WHERE id=1");
    check(!in_array(1,array_column(sports_api_tree(['only_enabled'=>true,'only_enabled_layouts'=>true])['layouts'],'id'),true),'Layout with unknown sports key is omitted from public tree');
    sports_api_pdo()->exec("UPDATE iframes SET sport='' WHERE id=1");
    check(!in_array(1,array_column(sports_api_tree(['only_enabled'=>true,'only_enabled_layouts'=>true])['layouts'],'id'),true),'Layout with empty sports key is omitted from public tree');
    sports_api_pdo()->exec("UPDATE iframes SET sport='visible_on' WHERE id=1");
    tournament_save(['sports_category_id'=>$on['id'],'title'=>'Visible peer','odds_sport_key'=>'visible_peer','enabled'=>1,'active'=>1]);
    $peerId=sports_api_save(array_replace($inputPlain,['id'=>0,'name'=>'Visible peer feed','sport'=>'visible_peer','markets'=>'h2h','api_url'=>'https://example.com/peer']));
    tournament_save(['sports_category_id'=>$on['id'],'title'=>'Visible outrights','odds_sport_key'=>'visible_winner','enabled'=>1,'active'=>1,'has_outrights'=>1]);
    $outrightsId=sports_api_save(array_replace($inputPlain,['id'=>0,'name'=>'Visible outrights feed','sport'=>'visible_winner','markets'=>'outrights','api_url'=>'https://example.com/outrights']));
    tournament_save(['sports_category_id'=>$off['id'],'title'=>'Hidden peer','odds_sport_key'=>'hidden_peer','enabled'=>1,'active'=>1]);
    $otherCategoryId=sports_api_save(array_replace($inputPlain,['id'=>0,'name'=>'Hidden peer feed','sport'=>'hidden_peer','markets'=>'h2h','api_url'=>'https://example.com/hidden']));
    $initialOutrightsLayout=sports_api_get($outrightsId)['layout_config'];
    $initialOtherCategoryLayout=sports_api_get($otherCategoryId)['layout_config'];
    $sharedLayout=sports_api_validate_layout([field('shared-title','$.title','title')]);
    $templateInput=array_replace($inputPlain,[
        'id'=>$categoryLayoutIds['visible_on'],
        'sport'=>'visible_on',
        'layout_config'=>$sharedLayout,
        'markets'=>'h2h',
    ]);
    sports_api_save($templateInput);
    $peer=sports_api_get($peerId);
    check($peer['layout_config']===$sharedLayout,'Category layout edits propagate to sibling tournament feeds');
    check($peer['sport']==='visible_peer'&&$peer['markets']==='h2h'&&$peer['api_url']==='https://example.com/peer','Category layout propagation preserves each feed configuration');
    check(sports_api_get($outrightsId)['layout_config']===$initialOutrightsLayout,'Outrights layouts remain separate from tournament layouts');
    check(sports_api_get($otherCategoryId)['layout_config']===$initialOtherCategoryLayout,'Category layout propagation does not cross sports categories');
    $visibleGroups=sports_api_layout_groups();
    $tournamentGroup=array_values(array_filter($visibleGroups,fn($group)=>$group['category']==='Basketball'&&$group['type']==='tournaments'))[0]??null;
    $outrightsGroup=array_values(array_filter($visibleGroups,fn($group)=>$group['category']==='Basketball'&&$group['type']==='outrights'))[0]??null;
    check($tournamentGroup!==null&&!in_array($categoryLayoutIds['visible_on'],$tournamentGroup['ids'],true)&&in_array($peerId,$tournamentGroup['ids'],true),'Category editor groups only active tournament feeds');
    check($outrightsGroup!==null&&$outrightsGroup['ids']===[$outrightsId],'Category editor groups outrights separately');
    $football=sports_category_save(['name'=>'Football','slug'=>'football','enabled'=>1]);
    $soccer=sports_category_save(['name'=>'Soccer','slug'=>'soccer','enabled'=>1]);
    tournament_save(['sports_category_id'=>$football['id'],'title'=>'Football league','odds_sport_key'=>'football_test_league','enabled'=>1,'active'=>1]);
    $footballId=sports_api_save(array_replace($inputPlain,['id'=>0,'name'=>'Football feed','sport'=>'football_test_league','markets'=>'h2h','api_url'=>'https://example.com/football']));
    tournament_save(['sports_category_id'=>$soccer['id'],'title'=>'Soccer league','odds_sport_key'=>'soccer_test_league','enabled'=>1,'active'=>1]);
    $soccerId=sports_api_save(array_replace($inputPlain,['id'=>0,'name'=>'Soccer feed','sport'=>'soccer_test_league','markets'=>'h2h','api_url'=>'https://example.com/soccer']));
    $footballLayout=sports_api_validate_layout([field('football-title','$.title','title')]);
    sports_api_save(array_replace($inputPlain,['id'=>$footballId,'sport'=>'football_test_league','markets'=>'h2h','layout_config'=>$footballLayout]));
    check(sports_api_get($soccerId)['layout_config']===$footballLayout,'Football and soccer categories share tournament layouts');
    $footballSoccerGroup=array_values(array_filter(sports_api_layout_groups(),fn($group)=>$group['category']==='Football / Soccer'&&$group['type']==='tournaments'))[0]??null;
    check($footballSoccerGroup!==null&&in_array($footballId,$footballSoccerGroup['ids'],true)&&in_array($soccerId,$footballSoccerGroup['ids'],true),'Football and soccer are shown as one category group');
    $export=sports_api_export_layouts([1,$visibleLayoutId]);
    check($export['format']==='sports-layouts' && count($export['layouts'])===2,'Export one or multiple saved layouts');
    check(!isset($export['layouts'][0]['id'],$export['layouts'][0]['enabled']),'Export excludes installation IDs and live state');
    $importIds=sports_api_import_layouts(json_encode($export,JSON_THROW_ON_ERROR));
    check(count($importIds)===2 && $importIds[0]!==1,'Import creates new identities');
    foreach ($importIds as $i=>$importId) {
        $imported=sports_api_get($importId);
        check(!$imported['enabled'] && $imported['layout_config']===sports_api_validate_layout($export['layouts'][$i]['layout_config']),'Imported layout blocks preserved and disabled');
        check($imported['title']===$export['layouts'][$i]['title'] && $imported['sport']===$export['layouts'][$i]['sport'],'Imported title and sport preserved');
    }
    $beforeCount=(int)sports_api_pdo()->query('SELECT COUNT(*) FROM iframes')->fetchColumn();
    $invalid=$export;$invalid['layouts'][1]['columns_per_row']=99;
    rejects(fn()=>sports_api_import_layouts(json_encode($invalid)),'Invalid batch rejected');
    check((int)sports_api_pdo()->query('SELECT COUNT(*) FROM iframes')->fetchColumn()===$beforeCount,'Invalid batch does not partially import');
    rejects(fn()=>sports_api_import_layouts('{broken'),'Malformed import rejected');
    rejects(fn()=>sports_api_import_layouts('{"format":"sports-layouts","version":2,"layouts":[]}'),'Unknown export version rejected');
    sports_api_pdo()->prepare('UPDATE iframes SET api_url=? WHERE id=?')->execute(['https://example.com/feed?apiKey=private-test-key',$importIds[0]]);
    check(!str_contains(json_encode(sports_api_export_layouts([$importIds[0]])),'private-test-key'),'Export strips literal API credential query values');
    $enabledCategories=sports_registry_pdo()->query('SELECT id FROM sports_categories WHERE enabled=1')->fetchAll(PDO::FETCH_COLUMN);
    $rowsBeforeEmptyReset=(int)sports_api_pdo()->query('SELECT COUNT(*) FROM iframes')->fetchColumn();
    sports_registry_pdo()->exec('UPDATE sports_categories SET enabled=0');
    rejects(fn()=>sports_api_reset_saved_layouts(),'Reset refuses to delete layouts when no active registered sports exist');
    check((int)sports_api_pdo()->query('SELECT COUNT(*) FROM iframes')->fetchColumn()===$rowsBeforeEmptyReset,'Empty reset preserves every existing saved row');
    $restoreCategory=sports_registry_pdo()->prepare('UPDATE sports_categories SET enabled=1 WHERE id=?');
    foreach($enabledCategories as $categoryId)$restoreCategory->execute([$categoryId]);
    $activeTournaments=tournament_get_all(null,true,true,true);
    $expectedTemplateCount=0;
    foreach($activeTournaments as $tournament){
        $expectedTemplateCount++;
        if(!empty($tournament['has_outrights'])&&!preg_match('/(?:^|_)(?:outrights|championship_winner|winner)(?:_|$)/',(string)$tournament['odds_sport_key']))$expectedTemplateCount++;
    }
    check(sports_api_reset_saved_layouts()===$expectedTemplateCount,'Reset replaces saved layouts with blank feeds for active registered sports');
    $freshRows=sports_api_pdo()->query('SELECT id,sport,markets,enabled,layout_config FROM iframes ORDER BY id')->fetchAll();
    check(count($freshRows)===$expectedTemplateCount&&(int)$freshRows[0]['id']===1,'Reset creates a fresh default iframe row and removes every old row');
    check(count(array_filter($freshRows,static fn(array $row):bool=>(int)$row['enabled']!==1||$row['layout_config']!=='[]'))===0,'Fresh sports feeds are enabled with empty visual designs');
    $freshPairs=array_column(array_map(static fn(array $row):array=>['pair'=>$row['sport'].':'.$row['markets']],$freshRows),'pair');
    foreach($activeTournaments as $tournament){
        $sport=(string)$tournament['odds_sport_key'];
        $isOutrightKey=preg_match('/(?:^|_)(?:outrights|championship_winner|winner)(?:_|$)/',$sport)===1;
        check(in_array($sport.':'.($isOutrightKey?'outrights':'h2h'),$freshPairs,true),'Fresh active sport feed created for '.$sport);
        if(!empty($tournament['has_outrights'])&&!$isOutrightKey)check(in_array($sport.':outrights',$freshPairs,true),'Fresh active outrights feed created for '.$sport);
    }
    $activeGroups=sports_api_layout_groups();
    check(!in_array('Hidden sport',array_column($activeGroups,'category'),true),'Category editor excludes disabled sports categories');
    tournament_save(['sports_category_id'=>$on['id'],'title'=>'New active feed','odds_sport_key'=>'basketball_new_active','enabled'=>1,'active'=>1]);
    check(sports_api_ensure_active_layouts()===1,'Newly active registry sports get a blank feed automatically');
    check((int)sports_api_pdo()->query("SELECT COUNT(*) FROM iframes WHERE sport='basketball_new_active'")->fetchColumn()===1,'New active feed becomes available to the category editor');
    $firstSavedDesign=sports_api_validate_layout([field('first-title','$.title','title')]);
    $importedDesign=sports_api_validate_layout([field('chosen-title','$.title','title')]);
    $savedDesignFile=['format'=>'sports-layouts','version'=>1,'layouts'=>[
        ['title'=>'Old layout A','sport'=>'basketball_new_active','markets'=>'h2h','api_url'=>'https://example.com/ignored','layout_config'=>$firstSavedDesign],
        ['title'=>'Old tennis layout','sport'=>'tennis_atp','markets'=>'outrights','api_url'=>'https://example.com/also-ignored','layout_config'=>$importedDesign],
    ]];
    $basketballTournamentGroup=array_values(array_filter(sports_api_layout_groups(),static fn(array $group):bool=>$group['category']==='Basketball'&&$group['type']==='tournaments'))[0]??null;
    check($basketballTournamentGroup!==null,'Active basketball category is available as an import destination');
    $feedUrls=[];
    foreach($basketballTournamentGroup['ids'] as $feedId)$feedUrls[$feedId]=sports_api_get($feedId)['api_url'];
    $importResult=sports_api_import_category_layout(json_encode($savedDesignFile,JSON_THROW_ON_ERROR),1,$basketballTournamentGroup['key']);
    check($importResult===['editor_id'=>$basketballTournamentGroup['editor_id'],'feed_count'=>count($basketballTournamentGroup['ids'])],'Import targets the selected category and reports updated feeds');
    foreach($basketballTournamentGroup['ids'] as $feedId){
        $feed=sports_api_get($feedId);
        check($feed['layout_config']===$importedDesign,'Selected saved design is applied to destination feed '.$feedId);
        check($feed['api_url']===$feedUrls[$feedId],'Import preserves destination feed settings '.$feedId);
    }
    rejects(fn()=>sports_api_import_category_layout(json_encode($savedDesignFile,JSON_THROW_ON_ERROR),9,$basketballTournamentGroup['key']),'Import rejects an out-of-range source layout selection');
    rejects(fn()=>sports_api_import_category_layout(json_encode($savedDesignFile,JSON_THROW_ON_ERROR),1,'inactive-category:tournaments'),'Import rejects inactive destinations');
    check(sports_api_get($basketballTournamentGroup['editor_id'])['layout_config']===$importedDesign,'Rejected imports leave the selected category design unchanged');
    $clearedTree=sports_api_tree(['only_enabled_layouts'=>true]);
    $clearedSportKeys=[];
    foreach($clearedTree['categories'] as $category)foreach($category['tournaments'] as $tournament)$clearedSportKeys[]=$tournament['odds_sport_key'];
    check($clearedTree['total_layouts']>0&&in_array('basketball_new_active',$clearedSportKeys,true),'Imported category designs publish layouts without hiding approved tournaments');
    // Shared category design syncs columns, item_limit and markets on save, and new tournaments inherit it automatically.
    $bballEditorId=$basketballTournamentGroup['editor_id'];
    $bballEditor=sports_api_get($bballEditorId);
    $syncedDesign=sports_api_validate_layout([field('synced-title','$.sport_title','title'),field('synced-home','$.home_team','data')]);
    sports_api_save([
        'id'=>$bballEditorId,
        'name'=>$bballEditor['title'],
        'sport'=>$bballEditor['sport'],
        'api_url'=>$bballEditor['api_url'],
        'root_path'=>$bballEditor['root_path'],
        'enabled'=>'1',
        'columns_per_row'=>3,
        'item_limit'=>4,
        'markets'=>'h2h,spreads,totals',
        'bookmakers'=>'editor_only_bm',
        'layout_config'=>$syncedDesign,
    ]);
    foreach($basketballTournamentGroup['ids'] as $feedId){
        $feed=sports_api_get($feedId);
        check($feed['layout_config']===$syncedDesign && $feed['columns_per_row']===3 && $feed['item_limit']===4 && $feed['markets']==='h2h,spreads,totals','Category save syncs layout, columns, item_limit and markets to feed '.$feedId);
        if($feedId!==$bballEditorId) check($feed['bookmakers']==='','Category save preserves per-feed bookmakers on feed '.$feedId);
    }
    $bballOutrightGroup=array_values(array_filter(sports_api_layout_groups(),static fn(array $group):bool=>$group['category']==='Basketball'&&$group['type']==='outrights'))[0]??null;
    if($bballOutrightGroup!==null){
        foreach($bballOutrightGroup['ids'] as $oId){
            check(sports_api_get($oId)['markets']==='outrights','Category tournament save leaves outrights markets unchanged');
        }
    }
    tournament_save(['sports_category_id'=>$on['id'],'title'=>'Future Basketball Cup','odds_sport_key'=>'basketball_future_cup','enabled'=>1,'active'=>1]);
    check(sports_api_ensure_active_layouts()===1,'Future active tournament gets a feed automatically');
    $futureId=(int)sports_api_pdo()->query("SELECT id FROM iframes WHERE sport='basketball_future_cup'")->fetchColumn();
    $futureFeed=sports_api_get($futureId);
    check($futureFeed['layout_config']===$syncedDesign && $futureFeed['columns_per_row']===3 && $futureFeed['item_limit']===4 && $futureFeed['markets']==='h2h,spreads,totals','Future tournament inherits its category layout, columns, item_limit and markets automatically');
    // Layout groups prefer an enabled feed as editor_id over a disabled lower-id feed.
    sports_api_pdo()->prepare('UPDATE iframes SET enabled=0 WHERE id=?')->execute([$bballEditorId]);
    $bballGroupAfterDisable=array_values(array_filter(sports_api_layout_groups(),static fn(array $group):bool=>$group['category']==='Basketball'&&$group['type']==='tournaments'))[0]??null;
    check($bballGroupAfterDisable!==null && $bballGroupAfterDisable['editor_id']!==$bballEditorId && sports_api_get($bballGroupAfterDisable['editor_id'])['enabled']===true,'Category editor_id prefers an enabled feed over a disabled lower-id feed');
    sports_api_pdo()->prepare('UPDATE iframes SET enabled=1 WHERE id=?')->execute([$bballEditorId]);
    // Importing a same-type design applies columns, item_limit and markets too.
    $sameTypeExport=['format'=>'sports-layouts','version'=>1,'layouts'=>[
        ['title'=>'Exported Soccer','sport'=>'soccer_epl','markets'=>'h2h,spreads','columns_per_row'=>2,'item_limit'=>5,'api_url'=>'https://example.com/ignored','layout_config'=>$firstSavedDesign],
    ]];
    sports_api_import_category_layout(json_encode($sameTypeExport,JSON_THROW_ON_ERROR),0,$basketballTournamentGroup['key']);
    check(sports_api_get($futureId)['columns_per_row']===2 && sports_api_get($futureId)['item_limit']===5 && sports_api_get($futureId)['markets']==='h2h,spreads','Same-type design import copies columns, item_limit and markets');
    echo "PASS: $count sports API checks\n";
}finally{foreach(glob($dir.'/*') as $file)if(is_file($file))unlink($file);rmdir($dir);}
