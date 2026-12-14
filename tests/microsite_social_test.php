<?php
declare(strict_types=1);
define('STUDIO_OPS',true);
require __DIR__.'/../public/app/microsite_data.php';
require __DIR__.'/../public/app/microsite_design.php';
function check(bool $ok,string $label):void{if(!$ok)throw new RuntimeException($label);echo "PASS: $label\n";}
$accepted=[
 ['instagram',' https://www.instagram.com/artist.studio/?igsh=tracking ','https://instagram.com/artist.studio'],
 ['threads','https://www.threads.com/@artist.studio','https://threads.com/@artist.studio'],
 ['threads','https://threads.net/@artist.studio','https://threads.net/@artist.studio'],
 ['x','https://twitter.com/artist_studio?s=21','https://twitter.com/artist_studio'],
 ['x','https://x.com/artist_studio','https://x.com/artist_studio'],
 ['facebook','https://www.facebook.com/profile.php?id=123456&tracking=ignored','https://facebook.com/profile.php?id=123456'],
 ['facebook','https://m.facebook.com/people/Artist-Studio/123456/','https://m.facebook.com/people/Artist-Studio/123456'],
 ['facebook','https://www.facebook.com/ArtistStudio','https://facebook.com/ArtistStudio'],
];
foreach($accepted as[$platform,$input,$output])check(microsite_social_url($platform,$input)===$output,'normalize '.$platform.' profile');
foreach(['javascript:alert(1)','data:text/html,<script>alert(1)</script>','//instagram.com/artist','http://instagram.com/artist','https://instagram.com.evil.test/artist','https://instagram.com@evil.test/artist','https://user:pass@instagram.com/artist','https://instagram.com:443/artist',"https://instagram.com\\@evil.test/artist",'https://instagram.com/%2f%2fevil.test','https://instagram.com/redirect?url=https://evil.test','https://instagram.com/p/post','https://instagram.com/','https://instagram.com/artist"onclick="alert(1)',[],str_repeat('a',501)]as$bad){
 $rejected=false;try{microsite_social_url('instagram',$bad);}catch(InvalidArgumentException){$rejected=true;}check($rejected,'reject unsafe or non-profile link');
}
$rejected=false;try{microsite_social_links(['unapproved'=>'https://example.com']);}catch(InvalidArgumentException){$rejected=true;}check($rejected,'platform allowlist enforced');
check(microsite_social_items(['social_links'=>['instagram'=>'javascript:alert(1)','threads'=>'https://threads.com/@artist']])===[['key'=>'threads','label'=>'Threads','url'=>'https://threads.com/@artist']],'render boundary omits invalid stored links');
check(microsite_social_items(microsite_settings_defaults())===[],'social links are empty by default');
$backgrounds=[];foreach(microsite_palette_choices()as$key=>$choice){$backgrounds[$key]=microsite_design_tokens(['palette'=>$key])['--gallery-background'];check($backgrounds[$key]===$choice['background'],'shared '.$key.' palette token');}
check(count(array_unique($backgrounds))===5&&$backgrounds['paper']==='#f3ebde'&&$backgrounds['mist']==='#f0f1f2','five distinct backgrounds include soft warm paper and very light gray');
foreach([
 ['instagram','artist.studio','https://instagram.com/artist.studio','artist.studio'],
 ['instagram','@artist.studio','https://instagram.com/artist.studio','artist.studio'],
 ['instagram','www.instagram.com/artist.studio/','https://instagram.com/artist.studio','artist.studio'],
 ['threads','@artist.studio','https://threads.com/@artist.studio','artist.studio'],
 ['x','artist_studio','https://x.com/artist_studio','artist_studio'],
 ['facebook','ArtistStudio','https://facebook.com/ArtistStudio','ArtistStudio'],
 ['facebook','https://facebook.com/profile.php?id=123456','https://facebook.com/profile.php?id=123456','profile.php?id=123456'],
]as[$platform,$input,$url,$display])check(microsite_social_input_url($platform,$input)===$url&&microsite_social_input_value($platform,$url)===$display,'friendly '.$platform.' input and display round-trip');
foreach(['javascript:alert(1)','https://evil.test/artist','//evil.test/artist','artist" onclick="alert(1)','https://instagram.com@evil.test/artist','artist/../../redirect',"bad\0name",[]]as$bad){$rejected=false;try{microsite_social_input_url('instagram',$bad);}catch(InvalidArgumentException){$rejected=true;}check($rejected,'friendly input preserves URL safety');}
check(microsite_social_input_url('instagram','')===''&&microsite_social_input_value('instagram','javascript:alert(1)')==='','empty handles remove links and unsafe stored values are not displayed');
