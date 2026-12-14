import layoutRules from '../../public/assets/microsite-layout-rules.json' with {type:'json'};
const catalogs={
 home:[
  {id:'home-letterbox',name:'The opening image',description:'One uninterrupted image makes the whole first impression.'},
  {id:'home-story',name:'A visual story',description:'Images and short passages unfold with a final quotation.'},
  {id:'home-editorial',name:'The artist’s edit',description:'A broad opening image, a short introduction and a balanced row of selected works.'},
  {id:'black',name:'Centered gallery',description:'A single column of artworks with centered captions.'}
 ],
 about:[
  {id:'about-diptych',name:'Two sides of the studio',description:'Two images share the opening, with a separate story beneath each. Best with two or more image-and-text sections.'},
  {id:'about-staggered',name:'Studio visit',description:'A portrait on the right, a process image on the left. Alternating spreads share the same outer edges.'},
  {id:'about-notes',name:'Portrait, story & notes',description:'A tall image, your biography and a separate column for extra text. Three clear areas on wide screens.'},
  {id:'black',name:'The reading room',description:'One image at a time above a quiet, left-aligned reading column.'}
 ],
 exhibitions:[
  {id:'exhibitions-journal',name:'Exhibition journal',description:'An introduction beside an image, with exhibition chapters arranged in two columns.'},
  {id:'exhibitions-opening',name:'Opening night',description:'A wide event image opens a lively, spacious exhibition story.'},
  {id:'exhibitions-ledger',name:'Exhibition ledger',description:'A tall image accompanies a continuous exhibition record on the right.'}
 ],
 press:[
  {id:'folio',name:'Critical voices',description:'A featured voice with elegantly indexed reviews.'},
  {id:'journal',name:'The arts desk',description:'An editorial opening and a grid of publication stories.'},
  {id:'panorama',name:'The quote panel',description:'A contrasting quotation panel followed by publication stories. Uses your website colors and fonts.'},
  {id:'black',name:'Quotation & reviews',description:'A full-width quotation followed by publication reviews.'}
 ],
 contact:[
  {id:'folio',name:'The studio door',description:'A short introduction with no message form. Add your email as a link if you like.'},
  {id:'contact-letterbox',name:'Across the studio',description:'A full-width image above equal text and message columns.'},
  {id:'black',name:'Centered invitation',description:'An image, introduction and message form in one centered column.'}
 ]
};
export const templateFields=['position','text_align','text_layout','image_width','image_align'];
// A design's own pages are layouts too. They are offered as Reset (designReset), not in the catalog, so the catalog stays as approved.
export const pageTemplateLayoutIds=[...new Set(['classic','editorial','showcase','folio','journal','panorama','about-portrait',...Object.values(catalogs).flat().map(item=>item.id),'rowan-home','rowan-about','rowan-exhibitions','rowan-press','rowan-contact','panorama-home','panorama-exhibitions'])];
export function capturePageLayout(page,source='original'){
 return {source,sections:page.content.map(node=>({id:node.props.id,type:node.type,props:Object.fromEntries(templateFields.filter(key=>Object.hasOwn(node.props,key)).map(key=>[key,node.props[key]]))}))};
}
export function originalPageLayout(page,recovered=null){
 if(!page.root?.props?.template_original&&!page.root?.props?.layout)return capturePageLayout(page);
 const saved=page.root?.props?.template_original||recovered;
 if(saved){const current=capturePageLayout(page);return {...saved,sections:current.sections.map(section=>saved.sections.find(before=>before.id===section.id&&before.type===section.type)||section)};}
 if(!page.root?.props?.layout)return capturePageLayout(page);
 const baseline=structuredClone(page);
 for(const node of baseline.content){const p=node.props;
  if(['Heading','Text','ImageWithText','ExhibitionHighlight','ContactInvitation'].includes(node.type))p.text_align='left';
  if(node.type==='Text')p.text_layout='reading';
  if(node.type==='ImageWithText')p.position='left';
  if(['Image','ImageWithText'].includes(node.type)){p.image_width=100;p.image_align='center';}
 }
 return capturePageLayout(baseline,'default');
}
export function pageTemplates(page,original=null){
 if(!catalogs[page])return [];
 const originalChoice={id:'original',name:original?.source==='default'?'Default layout':'Original layout',description:original?.source==='default'?'A familiar starting arrangement. Your earlier layout is not in the saved history.':'Return to your layout from before templates. Keep all your current content.'};
 return [originalChoice,...catalogs[page]];
}
/** The design's own page for this screen, offered first in every Templates list as the way back.
 * `design` comes from the editor boot data: {key,name,layouts:{home,about,...}}. */
export function designReset(page,design){
 const id=design?.layouts?.[page];
 if(!id||!pageTemplateLayoutIds.includes(id))return null;
 const known=catalogs[page]?.find(item=>item.id===id);
 const words='Back to the page this design was made with. Your pictures and words stay.';
 return {id,name:(design.name||'This design')+' page',description:known?known.name+'. '+words:words,duplicate:!!known};
}
// Templates only adjust presentation. Content, order, references and visibility remain intact.
export function applyPageTemplate(page,id,recovered=null){
 if(!['original',...pageTemplateLayoutIds].includes(id))throw new Error('Choose an available page template.');
 const result=structuredClone(page),original=originalPageLayout(page,recovered);result.root={props:{...result.root?.props}};
 if(id==='original'){
  if(!result.root.props.layout&&!result.root.props.template_original)return result;
  delete result.root.props.layout;
  result.root.props.template_original=structuredClone(original);
  for(const node of result.content){const before=original.sections.find(item=>item.id===node.props.id&&item.type===node.type);if(!before)continue;for(const key of templateFields){if(Object.hasOwn(before.props,key))node.props[key]=before.props[key];else delete node.props[key];}}
  return result;
 }
 result.root.props.layout=id;result.root.props.template_original=structuredClone(original);
 const rule=layoutRules[id];let imageIndex=0;
 result.content=result.content.map(node=>{
  const p=node.props,quote=node.type==='Text'&&p.text_style==='quote';
  if(['Heading','Text','ImageWithText','ExhibitionHighlight','ContactInvitation'].includes(node.type))p.text_align=quote?(rule.text_quote_align||rule.text_align):rule.text_align;
  if(node.type==='Text')p.text_layout=quote?(rule.quote_layout||rule.text_layout):rule.text_layout;
  if(node.type==='ImageWithText'){
   p.position=rule.position==='alternate-right'?(imageIndex++%2?'left':'right'):rule.position;
  }
  if(['Image','ImageWithText'].includes(node.type)){
   p.image_width=rule.image_width;
   p.image_align=rule.image_align;
  }
  return node;
 });
 return result;
}
