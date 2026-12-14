// Reset option (owner rule, 5 Oct 2026): the Templates list of every screen of every design offers that design's own page first.
// The table of pages lives in PHP (microsite_design_layouts); this reads it from there, so no design is named here.
import assert from 'node:assert/strict';
import {execFileSync} from 'node:child_process';
import path from 'node:path';
import {fileURLToPath} from 'node:url';
import {designReset,pageTemplates,applyPageTemplate,pageTemplateLayoutIds,templateFields} from '../frontend/microsite/page-templates.mjs';
const root=path.resolve(path.dirname(fileURLToPath(import.meta.url)),'..');
const dump="define('STUDIO_OPS',true);function db(){}function config(string $k,mixed $f=null):mixed{return $f;}require "+JSON.stringify(root+'/public/app/microsite_data.php')+";echo json_encode(['layouts'=>microsite_design_layouts(),'names'=>array_map(fn($p)=>$p['name'],microsite_design_presets())]);";
const {layouts,names}=JSON.parse(execFileSync('php',['-r',dump],{encoding:'utf8'}));
const screens=['home','about','exhibitions','press','contact'];
const catalog=screen=>pageTemplates(screen).slice(1);
// A small page of the kind every artist has: a heading, a picture with words, a quotation and some chosen works.
const sample=()=>({root:{props:{}},content:[
 {type:'Heading',props:{id:'h1',heading:'In the studio',text_align:'left'}},
 {type:'ImageWithText',props:{id:'i1',heading:'Portrait',body:'These words stay.',media:{kind:'portrait',id:7},position:'left',image_width:100,image_align:'center',text_align:'left'}},
 {type:'Text',props:{id:'t1',body:'A quotation that stays.',text_style:'quote',text_layout:'reading',text_align:'center'}},
 {type:'FeaturedWorks',props:{id:'f1',selection:'selected',artwork_ids:[1,2,3],limit:10}}
]});
const wordsOnly=page=>page.content.map(node=>({type:node.type,props:Object.fromEntries(Object.entries(node.props).filter(([key])=>!templateFields.includes(key)))}));
const arrangement=page=>page.content.map(node=>Object.fromEntries(templateFields.filter(key=>Object.hasOwn(node.props,key)).map(key=>[key,node.props[key]])));
let checks=0;const check=(ok,label)=>{assert(ok,label);checks++;};

check(Object.keys(layouts).length>=5,'there are designs to reset');
for(const [key,table] of Object.entries(layouts)){
 const design={key,name:names[key],layouts:table};
 for(const screen of screens){
  const label=key+' / '+screen;
  const reset=designReset(screen,design);
  check(reset!==null,label+': the Templates list has a Reset card');
  check(reset.id===table[screen],label+': Reset goes to the page the design starts with');
  check(pageTemplateLayoutIds.includes(reset.id),label+': Reset names a layout the editor can apply');
  check(reset.name===names[key]+' page',label+': the card is named after the design');
  check(reset.description.includes('Your pictures and words stay.'),label+': the card says the pictures and words stay');
  const known=catalog(screen).find(item=>item.id===reset.id);
  check(reset.duplicate===!!known,label+': a design page that is also a template is shown once, as Reset');
  if(known)check(reset.description.startsWith(known.name+'. '),label+': the template name is kept in the Reset card');
  // Ruin the page with some other template, then Reset. The arrangement is the design's, the pictures and words are untouched.
  const other=catalog(screen).find(item=>item.id!==reset.id);
  const ruined=applyPageTemplate(sample(),other.id);
  const restored=applyPageTemplate(ruined,reset.id);
  const direct=applyPageTemplate(sample(),reset.id);
  check(restored.root.props.layout===reset.id,label+': Reset puts the design page back');
  check(JSON.stringify(wordsOnly(restored))===JSON.stringify(wordsOnly(sample())),label+': every picture and every word is exactly as it was');
  check(JSON.stringify(arrangement(restored))===JSON.stringify(arrangement(direct)),label+': Reset gives the same arrangement however the page was changed in between');
  check(JSON.stringify(restored.root.props.template_original)===JSON.stringify(ruined.root.props.template_original),label+': the layout from before templates is still kept');
 }
}
// Nothing to reset to: no card, rather than a card that does nothing.
const anyDesign=Object.entries(layouts)[0];
check(designReset('home',null)===null&&designReset('home',{})===null&&designReset('home',{layouts:{}})===null,'no design, no Reset card');
check(designReset('home',{key:anyDesign[0],name:'X',layouts:{home:'not-a-layout'}})===null,'a layout the editor does not know gets no Reset card');
check(designReset('work',{key:anyDesign[0],name:'X',layouts:anyDesign[1]})===null,'a screen without a design page gets no Reset card');
// The older choices are untouched: your layout from before templates first, then the template catalog.
for(const screen of screens)check(pageTemplates(screen)[0].id==='original'&&pageTemplates(screen).length===catalog(screen).length+1,screen+': the Templates list still offers the layout from before templates');
console.log('PASS microsite_design_reset_test: '+checks+' checks');
