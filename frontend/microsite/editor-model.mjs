export function publicPressUrl(value){
 if(typeof value!=='string')return null;const raw=value.trim();if(raw.length>2048||!/^https:\/\//i.test(raw)||/[\s\\\u0000-\u001f\u007f]/u.test(raw))return null;
 try{const url=new URL(raw);return url.protocol==='https:'&&url.hostname&&!url.username&&!url.password?raw:null;}catch{return null;}
}
const stable=value=>JSON.stringify(value,(_,item)=>item&&typeof item==='object'&&!Array.isArray(item)?Object.fromEntries(Object.entries(item).sort(([a],[b])=>a.localeCompare(b))):item);

export function countPageChanges(savedDraft,currentDraft,page){
 const saved=savedDraft?.pages?.[page]?.content||[],current=currentDraft?.pages?.[page]?.content||[];
 const byId=new Map(saved.map(node=>[node.props.id,node]));let changes=0;
 for(const node of current){const before=byId.get(node.props.id);if(!before||stable(before)!==stable(node))changes++;byId.delete(node.props.id);}
 const savedOrder=saved.map(node=>node.props.id),currentOrder=current.map(node=>node.props.id),sameSections=savedOrder.length===currentOrder.length&&savedOrder.every(id=>currentOrder.includes(id));
 const reordered=sameSections&&stable(savedOrder)!==stable(currentOrder)?1:0;
 return changes+byId.size+reordered+(stable(savedDraft?.pages?.[page]?.root?.props||{})!==stable(currentDraft?.pages?.[page]?.root?.props||{})?1:0)+(stable(savedDraft?.navigation)!==stable(currentDraft?.navigation)?1:0)+(stable(savedDraft?.settings)!==stable(currentDraft?.settings)?1:0);
}

export function sectionTitle(node){return node?.props?.heading||node?.props?.title||node?.props?.quote||({Image:'Photo',FeaturedWorks:'Selected works',PressQuote:'Featured quotation',PressCoverage:'Coverage item',PressMentions:'Publication mentions',PressKit:'Press kit'}[node?.type])||'Untitled section';}
export function sectionSummary(node,index,total){return {title:sectionTitle(node),type:({Heading:'Heading and introduction',Text:node?.props?.text_style==='quote'?'Quote':'Text section',Image:'Full-width photo',ImageWithText:'Story with photo',FeaturedWorks:'Selected works',ExhibitionHighlight:'Exhibition or announcement',ContactInvitation:'Contact invitation',Divider:'Divider',PressQuote:'Featured quotation',PressCoverage:'Coverage item',PressMentions:'Publication mentions',PressKit:'Press kit'}[node?.type]||node?.type),hidden:!!node?.props?.hidden,position:`${index+1} of ${total}`};}
export function groupSummary(node,group,index=0,total=1){
 const p=node?.props||{};
 if(group==='text'){
  if(node?.type==='PressQuote')return [p.publication,p.date].filter(Boolean).join(' · ')||'Quotation and source';
  if(node?.type==='PressCoverage')return [p.format,p.date].filter(Boolean).join(' · ')||'Coverage details';
  if(node?.type==='PressMentions')return `${(p.mentions||[]).length} publication${(p.mentions||[]).length===1?'':'s'}`;
  if(node?.type==='PressKit')return publicPressUrl(p.url)?'Public link ready':'Add a public link';
  const paragraphs=Math.max(1,(p.body||p.summary||p.description||'').split(/\n\s*\n/).filter(Boolean).length);
  return `${(p.text_align||'left').replace(/^./,c=>c.toUpperCase())} aligned · ${paragraphs} paragraph${paragraphs===1?'':'s'}`;
 }
 if(group==='photo')return `${p.image_width??100}% · ${p.image_fit||'natural'} shape`;
 if(group==='quote')return ({before:'Above main text',after:'Below main text',lower:'Center in remaining space',bottom:'Bottom beside image'}[p.secondary_position]||'Quote settings');
 return `${p.hidden?'Hidden':'Visible'} · ${index+1} of ${total}`;
}
export function reorderSections(content,from,to){const next=content.slice();if(from<0||to<0||from>=next.length||to>=next.length||from===to)return next;const [item]=next.splice(from,1);next.splice(to,0,item);return next;}

export function starterLayouts(page,{artistName='The artist',currentText='',firstArtworkId=null}={}){
 const id=kind=>'new-'+kind;
 if(page==='press')return [
  {id:'press-quote',label:'Featured quotation',description:'Lead with one strong review quotation.',preview:'quote',node:{type:'PressQuote',props:{id:id('PressQuote'),hidden:false,quote:'Add a memorable quotation.',publication:'Publication name',author:'Writer name',date:'Month Year',url:''}}},
  {id:'press-coverage',label:'Coverage item',description:'Add a review, interview, feature or podcast.',preview:'press',node:{type:'PressCoverage',props:{id:id('PressCoverage'),hidden:false,publication:'Publication name',date:'Month Year',format:'Review',title:`A story about ${artistName}`,summary:'Describe the coverage in one or two sentences.',link_label:'Read the piece',url:''}}},
  {id:'press-mentions',label:'Publication mentions',description:'List publications that have covered the work.',preview:'text',node:{type:'PressMentions',props:{id:id('PressMentions'),hidden:false,heading:'Also written about in',mentions:['Publication name']}}},
  {id:'press-kit',label:'Press kit',description:'Offer a public link to press materials.',preview:'press',node:{type:'PressKit',props:{id:id('PressKit'),hidden:false,heading:'Press kit',description:'High-resolution images, biography and artist statement.',updated:'',link_label:'Open press kit',url:'',file_detail:''}}}
 ];
 return [
  {id:'heading',label:'Heading and introduction',description:'A strong opening with a short introduction.',preview:'text',node:{type:'Heading',props:{id:id('Heading'),hidden:false,heading:'Add a heading',body:currentText||'Introduce this part of your work.',body_links:[],text_align:'left'}}},
  {id:'story-photo',label:'Story with photo',description:'An image beside a heading and story.',preview:'photo-left',node:{type:'ImageWithText',props:{id:id('ImageWithText'),hidden:false,heading:'Tell your story',body:currentText||'Write about the work, your process or this moment.',body_links:[],secondary_heading:'',secondary_body:'',secondary_body_links:[],secondary_style:'standard',secondary_align:'inherit',secondary_position:'after',media:null,alt:'',image_link:'none',position:'left',text_align:'left',image_width:100,image_align:'center',image_fit:'natural',image_rotation:0}}},
  {id:'full-photo',label:'Full-width photo',description:'Give one photograph or artwork the page.',preview:'photo-full',node:{type:'Image',props:{id:id('Image'),hidden:false,media:null,alt:'',caption:'',image_link:'none',image_width:100,image_align:'center',image_fit:'natural',image_rotation:0}}},
  {id:'text',label:'Text section',description:'A heading with flexible body copy.',preview:'text',node:{type:'Text',props:{id:id('Text'),hidden:false,heading:'Add a heading',body:currentText||'Write your text here.',body_links:[],text_align:'left',text_layout:'reading',text_style:'standard'}}},
  {id:'quote',label:'Quote',description:'A large, considered quotation.',preview:'quote',node:{type:'Text',props:{id:id('Text'),hidden:false,heading:'',body:'Add a quotation.',body_links:[],text_align:'center',text_layout:'reading',text_style:'quote'}}},
  {id:'works',label:'Selected works',description:'Choose recent or specific published works.',preview:'works',node:{type:'FeaturedWorks',props:{id:id('FeaturedWorks'),hidden:false,heading:'Selected works',artwork_ids:firstArtworkId?[firstArtworkId]:[],selection:firstArtworkId?'selected':'latest',limit:3,link_to:'artwork'}}},
  {id:'event',label:'Exhibition or announcement',description:'Title, venue, dates and supporting copy.',preview:'event',node:{type:'ExhibitionHighlight',props:{id:id('ExhibitionHighlight'),hidden:false,heading:'Current exhibition',title:'Exhibition title',venue:'Venue and location',dates:'Dates',body:'Add a short introduction.',body_links:[],text_align:'left'}}}
 ];
}
