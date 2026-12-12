/**
 * Checks absolute sports iframe image sources at root and under APP_BASE_PATH, including
 * fallbacks, saved columns, responsive layouts, and Jade colors.
 *
 * Seeds temporary sports fixtures and starts a local PHP server plus headless Chrome. Requires
 * PHP, Chrome/Chromium (CHROME_BINARY), and localhost listeners.
 *
 * Run from www: node admin/test/test-iframe-images.cjs
 * A successful run prints a pass message; failed assertions exit with an error.
 */
const fs=require('fs'),path=require('path'),os=require('os');
const assert=require('node:assert/strict');
const {spawn,spawnSync}=require('child_process');
const root=path.resolve(__dirname,'../..');
const temp=fs.mkdtempSync(path.join(os.tmpdir(),'sports-iframe-'));
const port=21000+Math.floor(Math.random()*20000);
const origin='http://127.0.0.1:'+port;
const mountedOrigin='http://localhost:'+port;
const php=process.env.PHP_BINARY||'php';
const chrome=process.env.CHROME_BINARY||(process.platform==='darwin'?'/Applications/Google Chrome.app/Contents/MacOS/Google Chrome':'chromium');
const phpString=s=>"'"+s.replaceAll('\\','\\\\').replaceAll("'","\\'")+"'";
const setup=`<?php
putenv('APP_STORAGE_DIR='.__DIR__.'/storage');
putenv('DB_TYPE=sqlite');
require ${phpString(root+'/admin/includes/env.php')};
putenv('APP_BASE_PATH=');
putenv('SITE_BASE_URL=');
$_ENV['APP_BASE_PATH']=$_SERVER['APP_BASE_PATH']='';
$_ENV['SITE_BASE_URL']=$_SERVER['SITE_BASE_URL']='';
require ${phpString(root+'/admin/plugin/odds-api/includes/sports-images.php')};
require ${phpString(root+'/admin/plugin/odds-api/includes/sports-api.php')};
$c=sports_category_save(['name'=>'Basketball','slug'=>'basketball','enabled'=>1]);
$t=tournament_save(['sports_category_id'=>$c['id'],'title'=>'NBA','odds_sport_key'=>'basketball_nba','enabled'=>1]);
$p=sports_registry_pdo();
blog_setting_set('default_image','/uploads/blogs/site-default-abcdef.png');
foreach(['Home Team','Away Team'] as $name) {
 $p->prepare('INSERT INTO participants(sports_category_id,participant_id,name,slug,image_key,image_path,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?)')->execute([$c['id'],$name,$name,sports_registry_slugify($name),$name,'/uploads/sports/fixture.png',time(),time()]);
}
$p->exec("UPDATE participants SET image_path='/uploads/sports/missing.png' WHERE name='Away Team'");
sports_images_record('tournament',$t,'saved','/uploads/sports/fixture.png',['source'=>'sportsdataverse'],'');
$layout=[];
foreach(['sport','home_team','away_team'] as $source)$layout[]=['id'=>$source,'type'=>'image','path'=>'$.'.$source,'label'=>$source,'image_source'=>$source,'section'=>$source==='sport'?'title':'loop','width'=>'48px'];
$layout[]=['id'=>'unknown','type'=>'image','path'=>'$.unknown','label'=>'Unknown team','image_source'=>'team','section'=>'loop'];
$layout[]=['id'=>'team-label','type'=>'field','path'=>'$.home_team','label'=>'Home team'];
$layout[]=['id'=>'odds-button','type'=>'button','path'=>'','label'=>'View odds','style'=>'brand','url'=>'#odds'];
$data=sports_api_project([(object)['sport_key'=>'basketball_nba','home_team'=>'Home Team','away_team'=>'Away Team','unknown'=>'Unknown Team']],$layout,1,0,'basketball_nba');
file_put_contents(__DIR__.'/response.json',json_encode(['ok'=>true,'enabled'=>true,'title'=>'NBA','updatedAt'=>gmdate('c')]+$data));
`;
fs.writeFileSync(path.join(temp,'setup.php'),setup);
const seeded=spawnSync(php,[path.join(temp,'setup.php')],{encoding:'utf8'});
if(seeded.status!==0)throw new Error(seeded.stderr||seeded.stdout);
fs.writeFileSync(path.join(temp,'fixture.png'),Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==','base64'));
fs.writeFileSync(path.join(temp,'assert.js'),`
let tries=0;
const {appBasePath,uploadBaseUrl}=document.querySelector('#events').dataset;
const timer=setInterval(async ()=>{
 const imgs=[...document.querySelectorAll('img.api-img')];
 if(imgs.length===4 && imgs.every(img=>img.complete)) {
  clearInterval(timer);
  const imageOrigin=new URL(uploadBaseUrl).origin;
  const ok=imgs.every(img=>img.naturalWidth>0 && img.clientWidth>0 && img.clientHeight>0 && new URL(img.src).origin===imageOrigin);
  if (!ok) { document.querySelector('#test-result').textContent='FAIL: image did not load'; return; }
  const images=imgs.map(img=>[img.getAttribute('src'),img.clientWidth,img.clientHeight]);
  const colors={
   body:getComputedStyle(document.body).backgroundColor,
   label:getComputedStyle(document.querySelector('#events .api-label')).color,
   button:getComputedStyle(document.querySelector('#events .primary-emerald-button')).backgroundColor,
  };
  const appModule=new URL(document.querySelector('script[type="module"][src*="/public/app.js"]').src);
  const rendererModule=new URL('render.js',appModule);
  rendererModule.search=appModule.search;
  if (!appModule.searchParams.get('v') || !performance.getEntriesByName(rendererModule.href).length) {
   document.querySelector('#test-result').textContent='FAIL: iframe app and renderer did not load the same asset version'; return;
  }
  const {renderLayout}=await import(rendererModule);
  const fixture=document.createElement('div');
  fixture.style.width='1000px';document.body.append(fixture);
  const field={type:'field',value:'Team',width:'50%'};
  const record={blocks:[{type:'container',direction:'row',blocks:[field,field]}, {type:'loop',label:'Outcomes',columns:1,items:[{blocks:[{type:'field',value:'2.10'}]}]}]};
  renderLayout(fixture,{columns:2,records:[record,record]});
  const grid=fixture.querySelector('.api-grid');
  const fields=fixture.querySelectorAll('.api-container-row > .api-field');
  const desktop=getComputedStyle(grid).gridTemplateColumns.split(' ').length===2;
  const widths=fields.length===4 && Math.abs(fields[0].getBoundingClientRect().top-fields[1].getBoundingClientRect().top)<1;
  const borders=[...fixture.querySelectorAll('.api-loop')].every(n=>parseFloat(getComputedStyle(n).borderTopWidth)>0);
  const geometry=[...fixture.querySelectorAll('.api-grid,.api-card,.api-container-row,.api-field,.api-loop')].map(node=>[node.offsetLeft,node.offsetTop,node.offsetWidth,node.offsetHeight]);
  fixture.style.width='600px';
  const stacked=getComputedStyle(grid).gridTemplateColumns.split(' ').length===1
    && fields[1].getBoundingClientRect().top>fields[0].getBoundingClientRect().top
    && Math.abs(fields[0].getBoundingClientRect().width-fields[0].parentElement.getBoundingClientRect().width)<1;
  fixture.style.width='320px';
  const mobile=getComputedStyle(grid).gridTemplateColumns.split(' ').length===1;
  // Team logos with no image (or failed image without default fallback) render a visible placeholder.
  const phHost=document.createElement('div');
  phHost.style.width='600px';document.body.append(phHost);
  renderLayout(phHost,{columns:1,records:[{blocks:[
    {type:'image',image_source:'home_team',url:'',fallback_url:'',team_name:'Boston Celtics',image_width:'100%',width:'equal',section:'loop'},
    {type:'image',image_source:'away_team',url:'',fallback_url:'',team_name:'',image_width:'36px',section:'loop'},
    {type:'image',image_source:'team',url:'/uploads/sports/does-not-exist.png',fallback_url:'',team_name:'Arsenal',image_width:'36px',section:'loop'},
  ]}]},appBasePath,uploadBaseUrl);
  const uploadHost=document.createElement('div');
  const uploadPath='/uploads/sports/fixture.png';
  const canonicalOrigin='http://localhost:'+(Number(location.port)+1);
  const canonicalUploadBase=canonicalOrigin+appBasePath+'/uploads/';
  const canonicalLogo=canonicalOrigin+appBasePath+uploadPath;
  const externalLogo='http://127.0.0.2:'+location.port+uploadPath;
  renderLayout(uploadHost,{columns:1,records:[{blocks:[
    {type:'image',url:location.origin+uploadPath+'?v=1#logo'},
    {type:'image',url:appBasePath+uploadPath},
    {type:'image',url:canonicalLogo},
    {type:'image',url:externalLogo},
    {type:'image',url:'/assets/club.svg'},
  ]}]},appBasePath,canonicalUploadBase);
  const uploadSources=[...uploadHost.querySelectorAll('img')].map(img=>img.getAttribute('src'));
  const uploadUrlsOk=JSON.stringify(uploadSources)===JSON.stringify([
    canonicalLogo+'?v=1#logo',
    canonicalLogo,
    canonicalLogo,
    externalLogo,
    location.origin+'/assets/club.svg',
  ]);
  await new Promise(r=>setTimeout(r,200));
  const phs=[...phHost.querySelectorAll('.api-img-placeholder')];
  const phOk=phs.length===3
    && phs[0].textContent==='BC' && phs[0].clientWidth>=32 && phs[0].clientWidth<=44 && Math.abs(phs[0].clientWidth-phs[0].clientHeight)<=1
    && !!phs[1].querySelector('svg.api-img-placeholder-icon') && phs[1].clientWidth>0 && phs[1].clientHeight>0
    && phs[2].textContent==='AR' && phs[2].clientWidth>0 && phs[2].clientHeight>0;
  const passed=desktop&&widths&&borders&&mobile&&stacked&&phOk&&uploadUrlsOk;
  document.querySelector('#test-result').textContent=passed?JSON.stringify({images,colors,geometry}):'FAIL: layout '+JSON.stringify({desktop,widths,borders,mobile,stacked,phOk,phCount:phs.length,phTexts:phs.map(n=>n.textContent),uploadUrlsOk,uploadSources});
 } else if(++tries>50) { clearInterval(timer);document.querySelector('#test-result').textContent='FAIL: expected four images; got '+imgs.length; }
},100);
`);
fs.writeFileSync(path.join(temp,'router.php'),`<?php
$path=parse_url($_SERVER['REQUEST_URI'],PHP_URL_PATH);
$base=str_starts_with($path,'/bloggerist/')?'/bloggerist':'';
$path=substr($path,strlen($base));
if($path==='/odds-api/sports-layout.php'){header('Content-Type:application/json');readfile(__DIR__.'/response.json');exit;}
if($path==='/uploads/sports/fixture.png'||$path==='/uploads/blogs/site-default-abcdef.png'){header('Content-Type:image/png');readfile(__DIR__.'/fixture.png');exit;}
if($path==='/assert.js'){header('Content-Type:text/javascript');readfile(__DIR__.'/assert.js');exit;}
if($path==='/odds-api/'){
 putenv('APP_BASE_PATH='.($base?:'/'));
 putenv('SITE_BASE_URL='.($base!==''?${phpString(mountedOrigin)}:${phpString(origin)}).'/frontend/');
 ob_start();require ${phpString(root+'/admin/plugin/odds-api/public/index.php')};$html=ob_get_clean();
 echo str_replace('</body>','<div id="test-result">RUNNING</div><script src="/assert.js"></script></body>',$html);exit;
}
if($base!==''&&preg_match('~^/admin/plugin/odds-api/public/[A-Za-z0-9_.-]+\\.(css|js)$~D',$path,$asset)){
 $file=${phpString(root)}.$path;
 if(!is_file($file)){http_response_code(404);exit;}
 header('Content-Type:'.($asset[1]==='css'?'text/css':'text/javascript'));
 readfile($file);exit;
}
return false;
`);
const server=spawn(php,['-S','127.0.0.1:'+port,'-t',root,path.join(temp,'router.php')],{stdio:'ignore'});
function checkBrowser(theme,base=''){
 const url=origin+base+'/odds-api/?iframe=1'+(theme?'&theme='+theme:'');
 const profile=path.join(temp,'chrome-'+(base?'mounted-':'root-')+(theme||'default'));
 const result=spawnSync(chrome,['--headless','--disable-gpu','--no-first-run','--no-default-browser-check','--user-data-dir='+profile,'--dump-dom','--virtual-time-budget=7000',url],{encoding:'utf8',timeout:30000,maxBuffer:2e6});
 const match=result.stdout?.match(/<div id="test-result">([\s\S]*?)<\/div>/);
 assert.ok(match?.[1]?.startsWith('{'),match?.[1]||result.error||result.stderr?.slice(-1000)||'Browser failed');
 return JSON.parse(match[1]);
}
setTimeout(()=>{
 try {
  const standard=checkBrowser('');
  const jade=checkBrowser('jade');
  const mounted=checkBrowser('','/bloggerist');
  const expectedPaths=[
   '/uploads/sports/fixture.png',
   '/uploads/sports/fixture.png',
   '/uploads/blogs/site-default-abcdef.png',
   '/uploads/blogs/site-default-abcdef.png',
  ];
  assert.deepEqual(standard.images.map(([src])=>src),expectedPaths.map(src=>origin+src),'The saved logos and fallback images load at their absolute site URLs');
  assert.deepEqual(mounted.images,standard.images.map(([, ...size],index)=>[mountedOrigin+'/bloggerist'+expectedPaths[index],...size]),'Mounted iframe loads saved and fallback images from the canonical origin beneath APP_BASE_PATH');
  assert.deepEqual(jade.images,standard.images,'Theme preserves saved image sources and dimensions');
  assert.deepEqual(jade.geometry,standard.geometry,'Theme preserves card, grid, and loop geometry');
  assert.equal(standard.colors.body,'rgb(7, 18, 14)','Default embed keeps its body color');
  assert.equal(standard.colors.button,'rgb(1, 98, 66)','Default embed keeps its button color');
  assert.notEqual(standard.colors.label,jade.colors.label,'Jade label colors are opt-in');
  assert.deepEqual(jade.colors,{body:'rgb(255, 255, 255)',label:'rgb(74, 98, 48)',button:'rgb(92, 118, 62)'});
  console.log('PASS: root and mounted absolute images, image fallbacks, saved columns, responsive layouts, and opt-in Jade colors');
 }finally{server.kill();setTimeout(()=>fs.rmSync(temp,{recursive:true,force:true}),500);}
},700);
