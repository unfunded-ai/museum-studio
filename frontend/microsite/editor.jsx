import React,{createContext,useContext,useEffect,useLayoutEffect,useRef,useState} from 'react';
import {createRoot} from 'react-dom/client';
import {Puck,Render,createUsePuck} from '@puckeditor/core';
import '@puckeditor/core/puck.css';
import './editor.css';
import {moveLinks,linkParts} from './text-links.mjs';
import LinkDialog from './link-dialog.jsx';
import InlineTextField,{GrowingTextarea} from './inline-fields.jsx';
import {countPageChanges,groupSummary,reorderSections,starterLayouts,publicPressUrl} from './editor-model.mjs';
import {EditorDrawer,EditorToolbar,InspectorGroup,SectionRail} from './editor-shell.jsx';
import {applyPageTemplate} from './page-templates.mjs';
import {EditorTabs,TemplateChoices} from './page-templates.jsx';
import {PressCanvas,pressDefaults,pressLabels} from './press-sections.jsx';

const usePuck=createUsePuck();
// Questions are asked in Studio's own popup, never the browser's (owner, 24 October 2026).
// Without Studio's popup nothing is asked and nothing is removed: safe, never the browser's box.
const askStudio=(title,line,action,yes)=>{const ask=window.museumConfirm;if(typeof ask!=='function')return;ask({title,lines:[line],action}).then(ok=>{if(ok)yes();});};
// Unsaved edits are kept in this browser, per studio, signed-in person and website page,
// until they are saved or discarded, so closing the tab never loses them silently.
// Signing out clears them (app-core.js clears every "studio-unsent|" key).
const keepWrite=value=>{if(!keepKey||(value&&document.documentElement.dataset.studioSigningOut))return;try{if(value)localStorage.setItem(keepKey,JSON.stringify(value));else localStorage.removeItem(keepKey);}catch(_){/* storage full or switched off */}};
const askWords={removeLink:'Remove this link?',removeLinkAction:'Remove link',deleteSection:'Delete this section?',deleteSectionAction:'Delete section',removeImage:'Remove this image?',removeImageAction:'Remove image',removeWork:'Remove this work from the section?',removeWorkAction:'Remove work',leaveTitle:'Leave without saving your changes?',leaveLine:'Changes you have not saved as a draft or published will be lost.',leaveAction:'Leave without saving',keepEditing:'Keep editing',keptTitle:'You have unsaved changes from earlier.',keptLine:'They were kept on this computer when the editor closed. Restore them to keep working, or discard them.',keptRestore:'Restore them',keptDiscard:'Discard'};
const boot=JSON.parse(document.getElementById('microsite-editor-data').textContent);
const pageKey=['home','about','exhibitions','press','contact'].includes(boot.page)?boot.page:'home';
const keepKey=/^[1-9][0-9]*-[1-9][0-9]*$/.test(String(boot.keep_scope||''))?'studio-unsent|'+boot.keep_scope+'|website|'+pageKey:'';
const works=boot.works||[];
const showContactHeading=!(Number(boot.site.studio_id)===19&&boot.site.slug==='alexrowantwo');
const LayoutPreviewContext=createContext(false);
const ContactHeadingContext=createContext({heading:'Send a message',onChange:()=>{}});
const placeholderUrl=shape=>new URL('microsite-placeholder-'+shape+'.svg',new URL(boot.layouts_css,location.href)).href;
const labels={Heading:'Heading',Text:'Text section',Image:'Image',ImageWithText:'Image with text',FeaturedWorks:'Featured works',ExhibitionHighlight:'Current exhibition',ContactInvitation:'Contact invitation',Divider:'Divider',Quote:'Quote',...pressLabels};
const defaults={Heading:{heading:'',body:'',text_align:'left'},Text:{heading:'',body:'',text_align:'left',text_layout:'reading',text_style:'standard'},Image:{media:null,alt:'',caption:'',image_link:'none',image_width:60,image_align:'center',image_fit:'natural',image_rotation:0},ImageWithText:{heading:'',body:'',secondary_heading:'',secondary_body:'',secondary_style:'standard',secondary_align:'inherit',secondary_position:'after',media:null,alt:'',image_link:'none',position:'left',text_align:'left',image_width:100,image_align:'center',image_fit:'natural',image_rotation:0},FeaturedWorks:{heading:'Selected works',artwork_ids:[],selection:'latest',limit:10,link_to:'artwork'},ExhibitionHighlight:{heading:'',title:'',venue:'',dates:'',body:'',text_align:'left'},ContactInvitation:{heading:'Start a conversation',body:'',text_align:'left'},Divider:{}};
Object.assign(defaults,pressDefaults);
for(const type of ['Heading','Text','ImageWithText','ExhibitionHighlight','ContactInvitation'])defaults[type].body_links=[];
defaults.ImageWithText.secondary_body_links=[];
const sectionLabel=node=>node.type==='Text'&&node.props.text_style==='quote'?'Quote':labels[node.type];
const mediaUrl=media=>media?.kind==='upload'?(window.__micrositeImages||boot.images||[]).find(i=>i.id===media.id)?.url:media?.kind==='portrait'?boot.portrait_url:works.find(w=>Number(w.id)===Number(media?.id))?.primary_image;
const cleanPage=data=>({root:{props:{...(data.root?.props?.layout?{layout:data.root.props.layout}:{}),...(data.root?.props?.template_original?{template_original:data.root.props.template_original}:{})}},content:data.content.map(n=>({type:n.type,props:Object.fromEntries(Object.keys({...defaults[n.type],id:'',hidden:false}).map(k=>[k,n.props[k]??(k==='hidden'?false:defaults[n.type][k])]))}))});
const stable=value=>JSON.stringify(value,(_,v)=>v&&typeof v==='object'&&!Array.isArray(v)?Object.fromEntries(Object.entries(v).sort(([a],[b])=>a.localeCompare(b))):v);
const snapshot=(draft,data)=>({...draft,pages:{...draft.pages,[pageKey]:cleanPage(data)}});
const missingMedia=m=>m?.kind==='upload'?!(window.__micrositeImages||boot.images||[]).some(i=>i.id===m.id):m?.kind==='artwork'?!works.some(w=>Number(w.id)===Number(m.id)):m?.kind==='portrait'&&!boot.portrait_url;
const headerTitle=()=>pageKey==='home'?boot.artist_name:(window.__micrositeDraft||boot.site.draft).navigation.find(n=>n.page===pageKey)?.label||pageKey;
function Paragraphs({text,links=[],id,field='body'}){
 const inline=(line,start)=>linkParts(line,start,links).map((part,i)=>part.url?<a key={i} className="artist-inline-link" href={part.url} target="_blank" rel="noopener noreferrer" title="Click to edit link" onClick={e=>{e.preventDefault();e.stopPropagation();window.dispatchEvent(new CustomEvent('microsite:edit-link',{detail:{id,field,index:part.index}}));}}>{part.text}</a>:part.text);
 const blocks=[];let paragraph=[],bullets=[],blankLines=0,hasContent=false,offset=0;
 const space=count=>{if(count>0)blocks.push(<div key={blocks.length} className="artist-text-space" aria-hidden="true" style={{'--blank-lines':count}}/>);};
 const lines=(text||'').split(/(\r\n|\r|\n)/);
 if(!(text||'').trim()){space(Math.floor(lines.length/2));return blocks;}
 const flushText=()=>{if(paragraph.length){blocks.push(<p key={blocks.length}>{paragraph.map((line,i)=><React.Fragment key={i}>{i>0?'\n':''}{inline(line.text,line.start)}</React.Fragment>)}</p>);paragraph=[];}};
 const flushList=()=>{if(bullets.length){blocks.push(<ul className="artist-bullets" key={blocks.length}>{bullets.map((line,i)=><li key={i}>{inline(line.text,line.start)}</li>)}</ul>);bullets=[];}};
 for(let at=0;at<lines.length;at+=2){const line=lines[at],start=offset;offset+=[...line].length+(lines[at+1]||'').length;
  if(!line.trim()){flushText();flushList();blankLines++;continue;}
  space(Math.max(0,blankLines-(hasContent?1:0)));blankLines=0;hasContent=true;
  const bullet=line.match(/^\s*[-•]\s+(.+)$/u);
  if(bullet){flushText();bullets.push({text:bullet[1],start:start+[...line].length-[...bullet[1]].length});}else{flushList();paragraph.push({text:line,start});}
 }
 flushText();flushList();space(blankLines);return blocks;
}
function ContactFormSample(){const {heading,onChange}=useContext(ContactHeadingContext);return <section className="artist-text artist-contact ms-contact-sample" aria-label="Contact form preview">{showContactHeading&&<h2><InlineTextField field="contact_form_heading" ariaLabel="Form heading" value={heading} maxLength={80} placeholder="Form heading" onChange={onChange}/></h2>}<button type="button" className="set-btn ms-contact-shortcut" onClick={e=>{e.stopPropagation();window.dispatchEvent(new CustomEvent('microsite:contact-options'));}}>Contact form settings</button><div aria-hidden="true"><div className="ms-sample-name-email"><div>Your name<span className="ms-sample-box"/></div><div>Email<span className="ms-sample-box"/></div></div><div>Message<span className="ms-sample-box ms-sample-message"/></div><span className="ms-sample-send">Send message</span></div><small>Open Preview to see the complete form.</small></section>;}
function Section({type,props:p}){
 const layoutPreview=useContext(LayoutPreviewContext);
 const [linkedEditing,setLinkedEditing]=useState(null);
 const dispatch=usePuck(state=>state.dispatch),appState=usePuck(state=>state.appState),selected=usePuck(state=>state.selectedItem)?.props.id===p.id;
 const sectionIndex=appState.data.content.findIndex(n=>n.props.id===p.id),hero=appState.data.content.find(n=>!n.props.hidden)?.props.id===p.id;
 const heading=hero&&p.heading===headerTitle()?'':p.heading;
 const replace=(key,value)=>dispatch({type:'replace',destinationIndex:sectionIndex,destinationZone:'root:default-zone',data:{type,props:{...p,[key]:value,...(['body','secondary_body'].includes(key)?{[key+'_links']:moveLinks(p[key]||'',value,p[key+'_links']||[])}:{})}}});
 const choose=(group='text',field=null,scroll=true,drawer=true)=>{window.__micrositeScrollSelection=scroll;dispatch({type:'setUi',ui:{itemSelector:{index:sectionIndex,zone:'root:default-zone'}}});window.dispatchEvent(new CustomEvent('microsite:open-group',{detail:{id:p.id,group,field,drawer}}));};
 const inlineBullet=event=>{if(event.key!=='Enter'||event.shiftKey||event.nativeEvent.isComposing)return;const field=event.currentTarget,value=field.value,pos=field.selectionStart;if(pos!==field.selectionEnd)return;const start=pos===0?0:value.lastIndexOf('\n',pos-1)+1,line=value.slice(start,pos);if(!/^\s*[-•]\s/.test(line))return;event.preventDefault();const empty=/^\s*[-•]\s*$/.test(line)&&(!value[pos]||value[pos]==='\n'),next=empty?value.slice(0,start)+value.slice(pos):value.slice(0,pos)+'\n• '+value.slice(pos);if(next.length>10000)return;replace('body',next);requestAnimationFrame(()=>{field.focus({preventScroll:true});field.setSelectionRange(empty?start:pos+3,empty?start:pos+3)});};
 const inline=(key,value,multiline=false,placeholder='Write here…')=>{
  if(!selected)return null;
  const linked=!!p[key+'_links']?.length;
  if(linked&&linkedEditing!==key)return <div className="ms-linked-copy" onClick={e=>{e.stopPropagation();setLinkedEditing(key);choose(key.startsWith('secondary_')?'quote':'text',null,false,false)}}><Paragraphs text={value} links={p[key+'_links']} id={p.id} field={key}/><button type="button" className="ms-linked-edit" onClick={()=>setLinkedEditing(key)}>Edit {key==='secondary_body'?'quote':'text'}</button></div>;
  return <InlineTextField field={key} value={value||''} multiline={multiline} maxLength={['body','secondary_body'].includes(key)?10000:500} placeholder={placeholder} autoFocus={linked} onBlur={()=>{if(linked)setLinkedEditing(null)}} onFocus={()=>choose(key.startsWith('secondary_')?'quote':'text',null,false,false)} onKeyDown={key==='body'?inlineBullet:undefined} onChange={next=>replace(key,next)}/>;
 };
 const img=layoutPreview?placeholderUrl(appState.data.root?.props?.layout==='about-diptych'?'spread':type==='ImageWithText'?(pageKey==='about'?'portrait':'square'):(appState.data.root?.props?.layout==='exhibitions-ledger'?'portrait':'landscape')):mediaUrl(p.media);
 const image=<div onClick={e=>{e.stopPropagation();choose('photo')}}>{img?<figure className={'artist-media artist-media-'+(p.image_align||'center')+' artist-fit-'+(p.image_fit||'natural')} style={{'--artist-image-width':(p.image_width??100)+'%'}}><div className="artist-media-box"><img src={img+(!layoutPreview&&p.media?.kind==='upload'&&p.image_rotation?'&turn='+p.image_rotation:'')} alt={layoutPreview?'Image placeholder':p.alt||''}/></div>{p.caption&&<figcaption>{p.caption}</figcaption>}</figure>:<figure className="artist-media artist-media-center"><div className="artist-media-box"><img src={placeholderUrl(type==='ImageWithText'?'portrait':'landscape')} alt="Choose an image"/></div><figcaption className="ms-editor-empty">Choose an image</figcaption></figure>}</div>;
 let body;
 if(['PressQuote','PressCoverage','PressMentions','PressKit'].includes(type)){
  if(type==='PressQuote'&&selected)body=<section className="artist-press-quote" onClick={()=>choose('text')}><blockquote>“{inline('quote',p.quote,true,'Add a memorable quotation.') }”</blockquote><p className="artist-press-meta"><cite>{p.publication}</cite>{p.author&&<span>{p.author}</span>}{p.date&&<span>{p.date}</span>}</p></section>;
  else if(type==='PressCoverage'&&selected)body=<article className="artist-press-coverage" onClick={()=>choose('text')}><div className="artist-press-source"><strong>{p.publication}</strong><small>{[p.date,p.format].filter(Boolean).join(' · ')}</small></div><div>{inline('title',p.title,false,'Coverage title')}{inline('summary',p.summary,true,'Describe this coverage.')}{publicPressUrl(p.url)&&<span className="artist-press-link">{p.link_label}</span>}</div></article>;
  else if(type==='PressKit'&&selected)body=<section className="artist-press-kit" onClick={()=>choose('text')}><div>{inline('heading',p.heading,false,'Press kit')}{inline('description',p.description,true,'Describe what is included.')}{p.updated&&<small>Updated {p.updated}</small>}</div>{publicPressUrl(p.url)&&<span className="artist-press-kit-action">{p.link_label} {p.file_detail&&<small>{p.file_detail}</small>}</span>}</section>;
  else body=<div onClick={()=>choose('text')}><PressCanvas type={type} props={p}/></div>;
 }else if(type==='Heading'||type==='Text'){
  body=<section onClick={()=>choose('text')} className={'artist-text artist-copy-'+(p.text_align||'left')+(type==='Text'?' artist-text-layout-'+(p.text_layout||'reading')+' artist-text-style-'+(p.text_style||'standard'):'')}>{selected?inline('heading',p.heading,false,'Add a heading'):heading&&<h2>{heading}</h2>}{selected?inline('body',p.body,true,p.text_style==='quote'?'Write your quote.':'Write an introduction.'):(p.body?<div className={type==='Text'?'artist-text-flow':''}><Paragraphs text={p.body} links={p.body_links} id={p.id}/></div>:!p.heading&&<p className="ms-editor-empty">{p.text_style==='quote'?'Write your quote.':'Write an introduction.'}</p>)}</section>;
 }else if(type==='Image')body=<section className="artist-image">{image}</section>;
 else if(type==='ImageWithText'){
  const contactLead=pageKey==='contact'&&hero&&img&&appState.data.root?.props?.layout!=='folio'&&(window.__micrositeDraft||boot.site.draft).settings.contact_form_enabled!==false,hasSecondary=!!(p.secondary_heading||p.secondary_body),position=['before','after','lower','bottom'].includes(p.secondary_position)?p.secondary_position:'after';
  const secondary=hasSecondary&&<div onClick={e=>{e.stopPropagation();choose('quote','secondary_body')}} className={'artist-copy-follow ms-editable-copy artist-text-style-'+(p.secondary_style||'standard')+' artist-copy-'+(p.secondary_align==='inherit'?p.text_align:p.secondary_align)+' artist-follow-position-'+position}>{selected?inline('secondary_heading',p.secondary_heading,false,'Optional quote heading'):p.secondary_heading&&<h2>{p.secondary_heading}</h2>}{selected?inline('secondary_body',p.secondary_body,true,'Write a quote or extra text.'):<Paragraphs text={p.secondary_body} links={p.secondary_body_links} id={p.id} field="secondary_body"/>}</div>;
  body=<section className={'artist-hero'+(p.position==='right'?' is-image-right':p.position==='above'?' is-image-above':'')+(contactLead?' artist-contact-lead':'')}>{contactLead?<div className="artist-contact-media">{image}<ContactFormSample/></div>:image}<div onClick={()=>choose('text')} className={'artist-copy-stack artist-copy-'+(p.text_align||'left')+(hasSecondary&&['lower','bottom'].includes(position)?' has-lower-follow':'')}>{position==='before'&&secondary}{selected?inline('heading',p.heading,false,'Add a heading'):heading&&<h2>{heading}</h2>}{selected?inline('body',p.body,true,'Write your text here.'):<Paragraphs text={p.body} links={p.body_links} id={p.id}/>} {position!=='before'&&secondary}</div></section>;
 }else if(type==='FeaturedWorks'){
  const chosen=p.selection==='selected'?p.artwork_ids.map(id=>works.find(w=>Number(w.id)===Number(id))).filter(Boolean):works,storyLayout=appState.data.root?.props?.layout==='home-story';
  body=<section className="artist-section artist-featured-works" onClick={()=>choose('text')}>{selected?inline('heading',p.heading,false,'Selected works'):heading&&<h2 className="artist-section-title">{heading}</h2>}<div className="artist-grid">{chosen.slice(0,p.limit).map(w=><div key={w.id}><img src={layoutPreview?placeholderUrl('portrait'):w.primary_image} alt={layoutPreview?'Image placeholder':w.title}/><h2>{w.title}</h2><p>{w.year_created}</p>{storyLayout&&(w.public_description||w.catalog_caption)&&<p className="artist-work-story">{(w.public_description||w.catalog_caption).split(/\n\s*\n/)[0]}</p>}</div>)}</div>{!chosen.length&&<p className="ms-editor-empty">Your published works will appear here.</p>}</section>;
 }else if(type==='ExhibitionHighlight')body=<section onClick={()=>choose('text')} className={'artist-text artist-event artist-copy-'+(p.text_align||'left')}>{selected?inline('heading',p.heading,false,'Current exhibition'):heading&&<h2>{heading}</h2>}<h3>{p.title||'Add an exhibition'}</h3>{p.venue&&<p>{p.venue}</p>}{p.dates&&<p>{p.dates}</p>}{selected?inline('body',p.body,true,'Add the exhibition story.'):<Paragraphs text={p.body} links={p.body_links} id={p.id}/>}</section>;
 else if(type==='ContactInvitation'){
  body=<section onClick={()=>choose('text')} className={'artist-text artist-copy-'+(p.text_align||'left')}>{selected?inline('heading',p.heading,false,'Start a conversation'):heading&&<h2>{heading}</h2>}{selected?inline('body',p.body,true,'Invite visitors to write.'):<Paragraphs text={p.body} links={p.body_links} id={p.id}/>}</section>;
 }
 else body=<hr className="artist-divider"/>;
 return <div className={'artist-page-item ms-editable-section'+(p.hidden?' is-hidden':'')+(selected?' is-selected':'')} data-section-id={p.id} data-block={type} data-style={p.text_style||undefined}><button type="button" className="ms-section-select" onClick={()=>choose('section')} aria-label={'Edit '+sectionLabel({type,props:p})}>{sectionLabel({type,props:p})}{p.hidden?' · Hidden':''}</button>{body}<div className="ms-insert-line"><button type="button" aria-label={'Add section after '+(labels[type]||type)} onClick={()=>window.dispatchEvent(new CustomEvent('microsite:insert',{detail:{after:p.id}}))}>+ Add a section here</button></div></div>;
}
function Frame({children,layout}){const s=(window.__micrositeDraft||boot.site.draft).settings;const lead=usePuck(state=>state.appState.data.content.find(n=>!n.props.hidden));const studioDoor=pageKey==='contact'&&layout==='folio';const formInLead=!studioDoor&&lead?.type==='ImageWithText'&&mediaUrl(lead.props.media);return <div style={boot.design_tokens||{}} className={`artist artist-style-${s.design_style||'classic'} artist-page-${pageKey} artist-palette-${s.palette} artist-template-${s.template} artist-layout-${layout||'classic'} artist-button-${s.button_style||'solid'}`}><div className="artist-inner"><div className={"artist-page-heading"+(pageKey==='home'||s.show_page_headings===false?' artist-page-heading-hidden':'')}><h1 className="artist-page-title">{headerTitle()}</h1></div><div className={'artist-page-content'+(pageKey==='press'?' artist-press':'')}>{pageKey==='press'&&s.show_page_headings===false&&<p className="artist-press-kicker">Press</p>}{children}</div>{pageKey==='contact'&&!studioDoor&&s.contact_form_enabled!==false&&!formInLead&&<ContactFormSample/>}</div></div>;}
const config={root:{fields:{},permissions:{edit:false,delete:false,duplicate:false,drag:false},render:Frame},components:Object.fromEntries(Object.keys(defaults).map(type=>[type,{label:labels[type],fields:{},defaultProps:{...defaults[type],hidden:false},permissions:{duplicate:false},render:p=><Section type={type} props={p}/> }]))};
const Button=({children,...props})=><button type="button" className="set-btn" {...props}>{children}</button>;
const helpText={
 'Insert link':'Select words in the text box, then choose Insert link and paste a public lookbook URL or another web address. You can also place the cursor where you want a new link. Click a link on the page to edit it.',
 Heading:'Add a heading for this section. Write the text that follows it in the Text box below.',
 Text:'Write or paste your text here. A blank line starts a new paragraph. Add bullet point starts a list; Enter adds another point, and Enter on an empty point ends the list.',
 'Exhibition title':'The name of this exhibition, shown underneath its section heading.',
 Venue:'Add the gallery or venue name and location. This is text, so you can write it your way.',
 Dates:'Write the exhibition dates as you want visitors to see them, for example September 12 – October 18, 2026.',
 'Image description':'Briefly describe the image for people using screen readers. This description is not a visible caption.',
 Caption:'Optional text directly underneath this image. Leave it blank for no caption.',
 'Text alignment':'Line up the text in this section on the left, in the center or on the right. Other sections keep their own alignment.',
 'Text layout':'Use a comfortable reading width, let the text use the full page width, or divide longer text into two columns. Two columns become one on phones.',
 'Text style':'Normal uses the website body font. Quote uses the heading font in a larger italic treatment.',
 'Image alignment':'Place the image on the left, in the center or on the right of its available space. Choose a smaller image size to make the difference visible.',
 'Image size':'Use the slider or Small, Medium, Large and Full buttons. Full fills the space available to this image; your website width stays the same.',
 'Image fit':'Natural follows the original image shape. Square, Portrait and Landscape fit the whole image inside that shape. No part of your artwork is cropped.',
 'Image beside text':'Place the image beside or above your text. On phones, the image and text stack automatically.',
 'Quote text':'Write your quote here. You can also click the quote on the page to open this box directly.',
 'Extra text':'Write the extra text beside this image. Click that text on the page to return here.',
 'Heading above this text (optional)':'Leave this empty for a quote without a heading.',
 'Quote or extra text alignment':'Line up this quote or extra text on the left, in the center, or on the right.',
 'Position beside the image':'Choose above or below the main text, the center of its remaining space, or the bottom beside the image.',
 'Image link':'Choose Open this artwork to make a published artwork image link to its details and inquiry options. Uploaded photographs can be left without a link.',
 'Existing image':'Reuse a website photo, your saved portrait or a published artwork. Choosing an image only changes this section.',
 'Upload a photo':'Choose a PNG, JPEG or WebP file up to 2 MB. It replaces the image in this section and stays available in your website photo library. Preview before saving or publishing.',
 'Rotate image':'Turn an uploaded photograph a quarter turn to the left or right. The preview shows the new orientation.',
 'Works to show':'Latest published works updates this selection automatically. Choose works lets you select individual published artworks below.',
 'When a work is clicked':'Open the artwork takes visitors to that piece’s details. Open the Work page takes them to your full collection.',
 'Number of works':'Show between 1 and 12 works in this section. Fewer may appear if fewer published works are available or selected.',
 'Select published works':'Tick the works to include. They appear in the order you select them. Only published works can appear on your website.',
 'Show this section':'Turn this off to keep the section in your editor but hide it from visitors after publishing. Turn it back on whenever you need it.',
 'Add section':'Add a heading, text, image or other section. Use Add section here between sections to choose the exact position. You can keep writing in the Text box after adding a heading.',
 'Preview your website':'See your current edits, including anything you have not saved. Switch between Desktop and Phone, then go back to editing. Preview does not save or publish.',
 'Save draft':'Keep your edits privately so you can return later. Visitors continue to see the published version.',
 'Publish changes':'Make this page’s current edits and the rest of your saved website drafts visible to visitors.',
 'Name in your website menu':'Use a short, clear name for this page. It becomes the menu link and the page title below the header.',
 'Visible in your website menu':'Turn this off to hide this page from the public menu and website. Your saved content stays in the editor.',
 'Contact form':'When on, visitors can send you a message from a form on your Contact page. When off, the form is hidden. You can add your email as a link in your Contact words.',
 'Undo and redo':'Undo reverses recent edits; Redo brings them back while you keep this editor open.',
 Publication:'Name the magazine, newspaper, journal, podcast or other source.',
 Writer:'Add the writer or interviewer when you want the credit to appear with the quotation.',
 Date:'Write the publication date as visitors should see it, for example March 2026.',
 'Public source link':'Optional. Paste the public https:// address for the original piece.',
 'Coverage title':'Use the title of the review, interview, feature or episode.',
 Summary:'Describe this coverage in one or two useful sentences.',
 'Link wording':'Write the short action visitors see, such as Read the review or Listen.',
 Publications:'Add one publication name per line.',
 Description:'Briefly explain what the press kit includes.',
 'Updated date':'Optional. Tell writers when the press kit was last updated.',
 'Button wording':'Write the action shown on the press-kit button.',
 'Public press kit link':'Paste a public https:// address. The button stays hidden until this link is valid.',
 'File detail':'Optional wording such as PDF · 18 MB.'
};
// Use the existing tooltip system; the anchor keeps its DOM enhancement outside React text nodes.
const Help=({label})=>helpText[label]?<span className="field-help-anchor ms-editor-help"><span className="help-dot" role="button" tabIndex={0} data-help={helpText[label]} data-help-label={'About '+label.toLowerCase()} onClick={e=>{e.preventDefault();e.stopPropagation();e.currentTarget.focus();}} onKeyDown={e=>{if(e.key===' '||e.key==='Enter'){e.preventDefault();e.currentTarget.focus();}}}>?</span></span>:null;
const HelpLabel=({label,help=label})=><span className="ms-control-label">{label} <Help label={help}/></span>;
const AlignChoices=({label,value,onChange})=><fieldset className="ms-choice-field"><legend><HelpLabel label={label}/></legend><div className="ms-align-choices">{['left','center','right'].map(align=><button type="button" key={align} aria-label={label+': '+align} aria-pressed={value===align} onClick={()=>onChange(align)}><span className={'ms-align-icon align-'+align} aria-hidden="true"><i/><i/><i/></span>{align==='center'?'Center':align[0].toUpperCase()+align.slice(1)}</button>)}</div></fieldset>;
function Editor(){
 const appState=usePuck(s=>s.appState),selectedItem=usePuck(s=>s.selectedItem),dispatch=usePuck(s=>s.dispatch);
 const [site,setSite]=useState(boot.site),[draft,setDraft]=useState(boot.site.draft),[mobile,setMobile]=useState(matchMedia('(max-width:1000px)').matches);
 const [chooser,setChooser]=useState(false),[insertIndex,setInsertIndex]=useState(0),[images,setImages]=useState(boot.images||[]),[busy,setBusy]=useState(false),[status,setStatus]=useState(''),[error,setError]=useState('');
 const [linkEditor,setLinkEditor]=useState(null);
 const [railCollapsed,setRailCollapsed]=useState(matchMedia('(max-width:1249px)').matches);
 const [railView,setRailView]=useState('sections'),[templatePreview,setTemplatePreview]=useState(null);
 const [focusRequest,setFocusRequest]=useState(null),[extraOpen,setExtraOpen]=useState(null);
 const [openGroup,setOpenGroup]=useState('text'),[drawerOpen,setDrawerOpen]=useState(false),[drawerView,setDrawerView]=useState('settings');
 const [preview,setPreview]=useState(''),[previewSize,setPreviewSize]=useState('desktop'),[contactOptions,setContactOptions]=useState(false);
 const current=useRef({}),busyRef=useRef(false),chooserDialog=useRef(null),previewDialog=useRef(null),fieldsRef=useRef(null),bodySelection=useRef(null);
 const savedSnapshot=useRef(stable(snapshot(boot.site.draft,boot.site.draft.pages[pageKey]))),savedDraft=useRef(snapshot(boot.site.draft,boot.site.draft.pages[pageKey]));
 window.__micrositeDraft=draft;window.__micrositeImages=images;current.current={site,draft,data:appState.data,mobile};
 const selected=selectedItem&&appState.data.content.find(n=>n.props.id===selectedItem.props.id),index=selected?appState.data.content.findIndex(n=>n.props.id===selected.props.id):-1;
 useLayoutEffect(()=>{const pending=bodySelection.current;if(!pending||pending.id!==selected?.props.id)return;const field=fieldsRef.current?.querySelector('[data-field="body"]');if(!field||field.value!==pending.value)return;bodySelection.current=null;field.focus({preventScroll:true});field.setSelectionRange(pending.caret,pending.caret);},[appState.data,selected?.props.id]);
 useEffect(()=>{if(!selected||openGroup===null)return;const groups=selected.type==='Image'?['photo','section']:selected.type==='Divider'?['section']:selected.type==='ImageWithText'?['text','photo','quote','section']:['text','section'];if(!groups.includes(openGroup))setOpenGroup(groups[0]);},[selected?.props.id,openGroup]);
 const currentDraft=snapshot(draft,appState.data),dirty=stable(currentDraft)!==savedSnapshot.current,changedCount=countPageChanges(savedDraft.current,currentDraft,pageKey);
 // Keep each completed edit as one recoverable snapshot, including menu and form settings.
 // Puck's debounced history can combine a saved edit with the next insertion.
 const undoStack=useRef([structuredClone(savedDraft.current)]),undoIndex=useRef(0),restoring=useRef(null);
 const [undoState,setUndoState]=useState({index:0,length:1});
 const currentKey=stable(currentDraft);
 // Kept edits from earlier: offered back once in Studio's own popup. Until that is answered nothing is overwritten.
 const keptAnswered=useRef(!keepKey);
 useEffect(()=>{if(!keepKey)return;let kept=null;try{kept=JSON.parse(localStorage.getItem(keepKey)||'null');}catch(_){keptAnswered.current=true;return;}
  if(!kept||!kept.draft?.pages?.[pageKey]||Date.now()-Number(kept.at||0)>7*864e5||kept.revision!==boot.site.revision||stable(kept.draft)===savedSnapshot.current){keepWrite(null);keptAnswered.current=true;return;}
  const offer=()=>{const ask=window.museumConfirm;if(typeof ask!=='function')return;ask({title:askWords.keptTitle,lines:[askWords.keptLine],action:askWords.keptRestore,cancel:askWords.keptDiscard}).then(restore=>{keptAnswered.current=true;if(!restore){keepWrite(null);return;}const target=structuredClone(kept.draft);setDraft(target);dispatch({type:'setData',data:target.pages[pageKey],recordHistory:true});});};
  if(typeof window.museumConfirm==='function'||document.readyState==='complete')offer();else window.addEventListener('load',offer,{once:true});
 },[]);
 useEffect(()=>{if(!keepKey||!keptAnswered.current)return;const timer=setTimeout(()=>keepWrite(dirty?{at:Date.now(),revision:site.revision,draft:currentDraft}:null),400);return()=>clearTimeout(timer);},[currentKey,dirty]);
 useEffect(()=>{const flush=()=>{if(!keepKey||!keptAnswered.current)return;const c=current.current,now=snapshot(c.draft,c.data);if(stable(now)!==savedSnapshot.current)keepWrite({at:Date.now(),revision:c.site.revision,draft:now});};const hidden=()=>{if(document.visibilityState==='hidden')flush();};window.addEventListener('pagehide',flush);document.addEventListener('visibilitychange',hidden);return()=>{window.removeEventListener('pagehide',flush);document.removeEventListener('visibilitychange',hidden);};},[]);
 useLayoutEffect(()=>{
  if(restoring.current===currentKey){restoring.current=null;return;}
  if(stable(undoStack.current[undoIndex.current])===currentKey)return;
  undoStack.current=[...undoStack.current.slice(0,undoIndex.current+1),structuredClone(currentDraft)].slice(-100);
  undoIndex.current=undoStack.current.length-1;setUndoState({index:undoIndex.current,length:undoStack.current.length});
 },[currentKey]);
 const historyReady=true;
 const select=(index,scroll=true)=>{window.__micrositeScrollSelection=scroll;dispatch({type:'setUi',ui:{itemSelector:{index,zone:'root:default-zone'}}});};
 const update=(key,value)=>dispatch({type:'replace',destinationIndex:index,destinationZone:'root:default-zone',data:{...selected,props:{...selected.props,[key]:value,...(['body','secondary_body'].includes(key)?{[key+'_links']:moveLinks(selected.props[key]||'',value,selected.props[key+'_links']||[])}:{})}}});
 const openTextLink=(node,key,start,end,linkIndex=-1)=>{
  const text=node.props[key]||'',links=node.props[key+'_links']||[];
  if(linkIndex<0)linkIndex=links.findIndex(l=>start===end?start>=l.start&&start<l.end:start<l.end&&end>l.start);
  if(linkIndex>=0){start=links[linkIndex].start;end=links[linkIndex].end;}
  setLinkEditor({id:node.props.id,key,start,end,index:linkIndex,label:[...text].slice(start,end).join(''),url:links[linkIndex]?.url||''});
 };
 const insertTextLink=key=>{const field=fieldsRef.current?.querySelector('[data-field="'+key+'"]');if(!field||busy)return;openTextLink(selected,key,[...field.value.slice(0,field.selectionStart)].length,[...field.value.slice(0,field.selectionEnd)].length);};
 useEffect(()=>{const edit=e=>{const {id,field,index:linkIndex}=e.detail||{},nodes=current.current.data.content,at=nodes.findIndex(n=>n.props.id===id);if(at<0||!['body','secondary_body'].includes(field)||!nodes[at].props[field+'_links']?.[linkIndex])return;select(at,false);openTextLink(nodes[at],field,0,0,linkIndex);};window.addEventListener('microsite:edit-link',edit);return()=>window.removeEventListener('microsite:edit-link',edit);},[]);
 const closeTextLink=()=>{const pending=linkEditor;setLinkEditor(null);if(pending)setFocusRequest({id:pending.id,field:pending.key});};
 const commitTextLink=(label,url,remove=false)=>{
  const {id,key,start,end,index:linkIndex}=linkEditor,content=current.current.data.content,node=content.find(n=>n.props.id===id);if(!node)return 'This section is no longer available.';
  const before=node.props[key]||'',chars=[...before],value=remove?before:chars.slice(0,start).join('')+label+chars.slice(end).join('');
  if(value.length>10000)return 'This text box is full. Shorten the text before adding a link.';
  let links=(node.props[key+'_links']||[]).filter((_,i)=>i!==linkIndex);
  if(!remove){links=moveLinks(before,value,links).filter(l=>l.end<=start||l.start>=start+[...label].length);links.push({start,end:start+[...label].length,url});links.sort((a,b)=>a.start-b.start);}
  if(links.length>50)return 'Use up to 50 links in each text box.';
  dispatch({type:'setData',data:{...current.current.data,content:content.map(n=>n.props.id===id?{...n,props:{...n.props,[key]:value,[key+'_links']:links}}:n)},recordHistory:true});closeTextLink();
 };
 const removeTextLink=()=>askStudio(askWords.removeLink,'You are about to remove the link from "'+linkEditor.label+'". Are you sure? The words will stay. You can add the link again'+(!mobile?' or use Undo before leaving the editor.':'.'),askWords.removeLinkAction,()=>commitTextLink('','',true));
 const openChooser=position=>{setInsertIndex(position);if(mobile)setDrawerOpen(false);setChooser(true);};
 useEffect(()=>{const open=e=>{setOpenGroup(e.detail?.group||'text');if(mobile&&e.detail?.drawer!==false){setDrawerView('settings');setDrawerOpen(true)}if(e.detail?.field)setFocusRequest({id:e.detail.id,field:e.detail.field});};window.addEventListener('microsite:open-group',open);return()=>window.removeEventListener('microsite:open-group',open);},[mobile]);
 useEffect(()=>{if(!focusRequest||focusRequest.id!==selected?.props.id)return;const frame=requestAnimationFrame(()=>{const field=(!mobile?document.querySelector('[data-section-id="'+selected.props.id+'"] [data-inline-field="'+focusRequest.field+'"]'):null)||fieldsRef.current?.querySelector('[data-field="'+focusRequest.field+'"]');if(!field)return;field.focus({preventScroll:true});field.scrollIntoView({block:'center',behavior:'instant'});setFocusRequest(null);});return()=>cancelAnimationFrame(frame);},[focusRequest,selected?.props.id,openGroup,drawerOpen,mobile]);

 // Unsaved edits and a Studio link (the sidebar, another page of the website): ask in Studio's
 // own popup first. There is no browser "Leave site?" box; closing the tab keeps the edits (above).
 // On window, so in-page links the editor handles itself (Preview website) have already said so.
 useEffect(()=>{const guard=async e=>{const c=current.current;if(e.defaultPrevented||e.button!==0||e.metaKey||e.ctrlKey||e.shiftKey||e.altKey||stable(snapshot(c.draft,c.data))===savedSnapshot.current)return;const link=e.target.closest?.('a[href]');if(!link||link.target==='_blank'||link.hasAttribute('download')||typeof window.museumConfirm!=='function')return;const target=new URL(link.href,location.href);if(target.origin!==location.origin||(target.pathname===location.pathname&&target.search===location.search&&target.hash))return;e.preventDefault();if(await window.museumConfirm({title:askWords.leaveTitle,lines:[askWords.leaveLine],action:askWords.leaveAction,cancel:askWords.keepEditing})){keptAnswered.current=false;keepWrite(null);location.href=target.href;}};window.addEventListener('click',guard);return()=>window.removeEventListener('click',guard);},[]);
 useEffect(()=>{const mq=matchMedia('(max-width:1000px)'),change=()=>setMobile(mq.matches);mq.addEventListener('change',change);return()=>mq.removeEventListener('change',change);},[]);
 useEffect(()=>{const mq=matchMedia('(max-width:1249px)'),change=()=>setRailCollapsed(mq.matches);mq.addEventListener('change',change);return()=>mq.removeEventListener('change',change);},[]);
 useEffect(()=>{setDrawerOpen(false);},[mobile,railCollapsed]);
 useEffect(()=>{const insert=e=>{const position=current.current.data.content.findIndex(n=>n.props.id===e.detail?.after)+1;setInsertIndex(position);setChooser(true);};window.addEventListener('microsite:insert',insert);return()=>window.removeEventListener('microsite:insert',insert);},[]);
 useEffect(()=>{if(chooser)chooserDialog.current?.showModal();else chooserDialog.current?.close();},[chooser]);
 useEffect(()=>{if(preview)previewDialog.current?.showModal();else previewDialog.current?.close();},[preview]);
 useEffect(()=>{if(!selected)return;if(window.__micrositeScrollSelection&&!mobile){window.__micrositeScrollSelection=false;requestAnimationFrame(()=>document.querySelector('[data-section-id="'+selected.props.id+'"]')?.scrollIntoView({block:'start',behavior:'instant'}));}},[selected?.props.id]);
 const action=async(name,template=null)=>{
  if(busyRef.current)return;busyRef.current=true;setBusy(true);setError('');setStatus(name==='preview'?'Preparing preview…':name==='publish'?'Publishing…':'Saving draft…');
  try{
   const c=current.current;const response=await fetch(boot.endpoint,{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/json'},body:JSON.stringify({csrf:boot.csrf,action:name,revision:c.site.revision,draft:snapshot(c.draft,template?applyPageTemplate(cleanPage(c.data),template.id,boot.original_layout):c.data),mode:'desktop',site_page:pageKey,layout_preview:!!template})});
   const result=await response.json();if(!response.ok||!result.ok)throw Error(result.error||'Please try again. Your edits are still here.');
   if(name==='preview'){
    const url=new URL(result.preview_url,location.href);if(url.origin!==location.origin||!['http:','https:'].includes(url.protocol))throw Error('The preview address was not valid.');
    setTemplatePreview(template);setPreview(url.href);setStatus(template?'Template preview only. Your page has not changed.':'Preview includes your unsaved edits.');
   }else{
    setSite(result.site);setDraft(result.site.draft);savedDraft.current=snapshot(result.site.draft,result.site.draft.pages[pageKey]);savedSnapshot.current=stable(savedDraft.current);dispatch({type:'setData',data:result.site.draft.pages[pageKey],recordHistory:false});
    setStatus(name==='publish'?(result.site.is_online?'Changes published.':'Changes published. Your website remains offline until you use the header switch.'):'Draft saved. Changes are not published.');
   }
  }catch(e){setError(e.message);setStatus('Your edits are still here.');}finally{busyRef.current=false;setBusy(false);}
 };
 useEffect(()=>{const open=()=>{setContactOptions(true);requestAnimationFrame(()=>{const panel=document.querySelector('.ms-contact-options');panel?.scrollIntoView({block:'center'});panel?.querySelector('input[type=checkbox]')?.focus({preventScroll:true});});};window.addEventListener('microsite:contact-options',open);return()=>window.removeEventListener('microsite:contact-options',open);},[]);
 const actionRef=useRef(action);actionRef.current=action;
 useEffect(()=>{const handler=e=>{if(['save','publish','preview'].includes(e.detail?.action))actionRef.current(e.detail.action);};window.addEventListener('microsite:action',handler);return()=>window.removeEventListener('microsite:action',handler);},[]);
 const layouts=starterLayouts(pageKey,{artistName:boot.artist_name,currentText:selected?.props?.body||'',firstArtworkId:works[0]?.id?Number(works[0].id):null});
 const add=choice=>{const node={...choice.node,props:{...choice.node.props,id:choice.node.type+'-'+crypto.randomUUID()}};dispatch({type:'setData',data:{...appState.data,content:[...appState.data.content.slice(0,insertIndex),node,...appState.data.content.slice(insertIndex)]},recordHistory:true});select(insertIndex);setChooser(false);setOpenGroup('text');};
 const historyStep=direction=>{const next=undoIndex.current+(direction==='back'?-1:1);if(next<0||next>=undoStack.current.length)return;const target=structuredClone(undoStack.current[next]),id=selected?.props.id;restoring.current=stable(target);undoIndex.current=next;setUndoState({index:next,length:undoStack.current.length});setDraft(target);dispatch({type:'setData',data:target.pages[pageKey],recordHistory:false});const at=target.pages[pageKey].content.findIndex(n=>n.props.id===id);if(target.pages[pageKey].content.length)select(at<0?Math.max(0,Math.min(index,target.pages[pageKey].content.length-1)):at,false);};
 const reorder=destinationIndex=>{dispatch({type:'setData',data:{...appState.data,content:reorderSections(appState.data.content,index,destinationIndex)},recordHistory:true});select(destinationIndex);};
 const reorderFrom=(source,destination)=>{dispatch({type:'setData',data:{...appState.data,content:reorderSections(appState.data.content,source,destination)},recordHistory:true});select(destination);};
 const deleteSection=()=>{if(busy||!selected)return;const name=selected.props.heading||selected.props.title||sectionLabel(selected);askStudio(askWords.deleteSection,`You are about to delete section ${index+1}: "${name}" from this page. Are you sure? You can use Undo before leaving the editor. After saving and leaving, this deletion cannot be undone.`,askWords.deleteSectionAction,()=>{dispatch({type:'remove',index,zone:'root:default-zone'});dispatch({type:'setUi',ui:{itemSelector:null}});setStatus('Section deleted. Save draft or publish to keep this change.');});};
 useEffect(()=>{const key=e=>{if(!(e.ctrlKey||e.metaKey)||!['z','y'].includes(e.key.toLowerCase())||!e.target.closest('.ms-editor')||preview||chooser||linkEditor)return;e.preventDefault();e.stopImmediatePropagation();if(historyReady&&!busy)historyStep(e.key.toLowerCase()==='y'||e.shiftKey?'forward':'back');};window.addEventListener('keydown',key,true);return()=>window.removeEventListener('keydown',key,true);},[historyReady,busy,preview,chooser,linkEditor,selected?.props.id]);
 const uploadPhoto=async event=>{
  const file=event.target.files?.[0];event.target.value='';if(!file||busyRef.current||!selected)return;
  if(file.size>2*1024*1024){setError('Choose a PNG, JPEG or WebP photo up to 2 MB.');return;}
  busyRef.current=true;setBusy(true);setError('');setStatus('Preparing your photo…');
  try{const form=new FormData();form.append('csrf',boot.csrf);form.append('photo',file);const r=await fetch(boot.upload_endpoint,{method:'POST',credentials:'same-origin',body:form});const result=await r.json();if(!r.ok||!result.ok)throw Error(result.error||'Your photo could not be uploaded.');setImages(current=>[...current,result.image]);update('media',{kind:'upload',id:result.image.id});setStatus('Photo added. Adjust its size and placement beside the page.');}catch(e){setError(e.message);}finally{busyRef.current=false;setBusy(false);}
 };
 const nav=draft.navigation.find(n=>n.page===pageKey),navUpdate=(key,value)=>setDraft({...draft,navigation:draft.navigation.map(n=>n.page===pageKey?{...n,[key]:value}:n)});
 const contactUpdate=(key,value)=>setDraft(d=>({...d,settings:{...d.settings,[key]:value}}));
 const writeBody=(value,caret)=>{if(value.length>10000){setError('This section has reached its text limit. Add another text section to continue.');return;}bodySelection.current={id:selected.props.id,value,caret};update('body',value);};
 const addBullet=()=>{const field=fieldsRef.current?.querySelector('[data-field="body"]');if(!field)return;const value=field.value,pos=field.selectionEnd,start=pos===0?0:value.lastIndexOf('\n',pos-1)+1,next=value.indexOf('\n',pos),end=next<0?value.length:next;const empty=!value.slice(start,end).trim();const before=value.slice(0,empty?start:end),insert=empty?'• ':'\n• ';writeBody(before+insert+value.slice(end),before.length+insert.length);};
 const continueBullet=event=>{if(event.key!=='Enter'||event.shiftKey||event.nativeEvent.isComposing)return;const field=event.currentTarget,value=field.value,pos=field.selectionStart;if(pos!==field.selectionEnd)return;const start=pos===0?0:value.lastIndexOf('\n',pos-1)+1,line=value.slice(start,pos);if(!/^\s*[-•]\s/.test(line))return;event.preventDefault();if(/^\s*[-•]\s*$/.test(line)&&(!value[pos]||value[pos]==='\n'))writeBody(value.slice(0,start)+value.slice(pos),start);else writeBody(value.slice(0,pos)+'\n• '+value.slice(pos),pos+3);};
 const textField=(key,label,rows)=>{const value=selected.props[key]??'',maxLength=['body','secondary_body'].includes(key)?10000:key==='url'?2048:500;return <label className="ms-field" key={key}><HelpLabel label={label}/>{rows?<GrowingTextarea data-field={key} aria-label={label} maxLength={maxLength} rows={rows} value={value} placeholder="Write your text here…" onKeyDown={key==='body'?continueBullet:undefined} onChange={e=>update(key,e.target.value)}/>:<input data-field={key} aria-label={label} maxLength={maxLength} value={value} onChange={e=>update(key,e.target.value)}/>}</label>;};
 const photoFields=()=>{const p=selected.props,m=p.media;return <>
  <div className="ms-photo-picker">{mediaUrl(m)?<img className="ms-photo-thumb" src={mediaUrl(m)+(m?.kind==='upload'&&p.image_rotation?'&turn='+p.image_rotation:'')} alt="Selected photo"/>:<div className="ms-photo-thumb ms-photo-empty" aria-hidden="true">Image</div>}<div><label className="ms-upload-button">{m?'Replace photo':'Upload a photo'}<input type="file" accept="image/png,image/jpeg,image/webp" aria-label="Upload a photo" onChange={uploadPhoto}/></label><small>PNG, JPEG or WebP · up to 2 MB <Help label="Upload a photo"/></small></div></div>
  <label className="ms-field"><HelpLabel label="Or choose an existing image" help="Existing image"/><select aria-label="Image" value={m?.kind==='upload'?'upload:'+m.id:m?.kind==='portrait'?'portrait':m?.id||''} onChange={e=>{const value=e.target.value,choose=()=>update('media',value.startsWith('upload:')?{kind:'upload',id:value.slice(7)}:value==='portrait'?{kind:'portrait'}:value?{kind:'artwork',id:Number(value)}:null);if(!value&&m)askStudio(askWords.removeImage,`You are about to remove the image from section ${index+1}: "${p.heading||labels[selected.type]}". Are you sure? The original image is kept; you can choose it again or use Undo.`,askWords.removeImageAction,choose);else choose();}}><option value="">Choose an image</option>{missingMedia(m)&&<option value={m.kind==='upload'?'upload:'+m.id:m.kind==='portrait'?'portrait':m.id}>No longer available</option>}{images.length>0&&<optgroup label="Website photos">{images.map(i=><option key={i.id} value={'upload:'+i.id}>{i.label}</option>)}</optgroup>}{boot.portrait_url&&<option value="portrait">Your saved portrait</option>}{works.length>0&&<optgroup label="Published artworks">{works.map(w=><option key={w.id} value={w.id}>{w.title}</option>)}</optgroup>}</select></label>
  <label className="ms-field"><HelpLabel label="Image link"/><select aria-label="Image link" value={p.image_link||'none'} onChange={e=>update('image_link',e.target.value)}><option value="none">No link</option><option value="artwork" disabled={m?.kind!=='artwork'}>Open this artwork</option></select><small>{m?.kind==='artwork'?'Visitors can click the image to see the artwork details.':'Choose a published artwork above to link to its details.'}</small></label>
  <fieldset className="ms-choice-field"><legend><HelpLabel label="Image size"/> <output>{p.image_width??100}%</output></legend><input className="ms-image-size" type="range" aria-label="Image size" min="20" max="100" step="5" value={p.image_width??100} onChange={e=>update('image_width',Number(e.target.value))}/><div className="ms-size-presets">{[[30,'Small'],[50,'Medium'],[75,'Large'],[100,'Full']].map(([size,label])=><button type="button" key={size} aria-label={'Image size: '+label} aria-pressed={p.image_width===size} onClick={()=>update('image_width',size)}><span style={{width:size+'%'}}/>{label}</button>)}</div></fieldset>
  <AlignChoices label="Image alignment" value={p.image_align||'center'} onChange={v=>update('image_align',v)}/>
  <fieldset className="ms-choice-field"><legend><HelpLabel label="Image fit"/></legend><div className="ms-fit-choices">{[['natural','Natural'],['square','Square'],['portrait','Portrait'],['landscape','Landscape']].map(([fit,label])=><button type="button" key={fit} aria-label={'Image fit: '+label} aria-pressed={(p.image_fit||'natural')===fit} onClick={()=>update('image_fit',fit)}><span className={'ms-fit-icon fit-'+fit}/>{label}</button>)}</div><small>Keep the whole image, or fit it inside a shape. Nothing is cropped.</small></fieldset>
  {m?.kind==='upload'&&<div className="ms-rotate"><Button onClick={()=>update('image_rotation',((p.image_rotation||0)+270)%360)}>↶ Rotate left</Button><Button onClick={()=>update('image_rotation',((p.image_rotation||0)+90)%360)}>↷ Rotate right</Button><Help label="Rotate image"/></div>}
  {selected.type==='ImageWithText'&&!mobile&&<fieldset className="ms-choice-field"><legend><HelpLabel label="Image beside text"/></legend><div className="ms-simple-choices">{['left','right','above'].map(pos=><button key={pos} type="button" aria-pressed={p.position===pos} onClick={()=>update('position',pos)}>{pos==='above'?'Image above text':'Image on the '+pos}</button>)}</div></fieldset>}
  <details className="ms-image-details"><summary>Image description{selected.type==='Image'?' & caption':''}</summary>{textField('alt','Image description')}{selected.type==='Image'&&textField('caption','Caption')}</details>
 </>;};
 const confirmRemoveWork=(id,yes)=>askStudio(askWords.removeWork,`You are about to remove "${works.find(w=>Number(w.id)===Number(id))?.title||"work "+id}" from section ${index+1}: "${selected.props.heading||sectionLabel(selected)}". Are you sure? The artwork is kept; you can select it again or use Undo.`,askWords.removeWorkAction,yes);
 const sectionFields=group=>{const type=selected.type,p=selected.props;
  if(group==='photo')return ['Image','ImageWithText'].includes(type)?photoFields():<p className="ms-group-empty">This section has no photo.</p>;
  if(group==='quote')return type==='ImageWithText'?<>{(p.secondary_heading||p.secondary_body||extraOpen===p.id)?<section className="ms-extra-copy" aria-label={p.secondary_style==='quote'?'Quote':'Extra text'}>{textField('secondary_body',p.secondary_style==='quote'?'Quote text':'Extra text',9)}<div className="ms-text-tools"><Button onMouseDown={e=>e.preventDefault()} onClick={()=>insertTextLink('secondary_body')}>Insert link</Button><Help label="Insert link"/></div><fieldset className="ms-choice-field"><legend><HelpLabel label="Position beside the image"/></legend><div className="ms-quote-positions">{[['before','Above main text'],['after','Below main text'],['lower','Center in remaining space'],['bottom','Bottom beside image']].map(([position,label])=><button key={position} type="button" aria-pressed={(p.secondary_position||'after')===position} onClick={()=>update('secondary_position',position)}>{label}</button>)}</div></fieldset>{textField('secondary_heading','Heading above this text (optional)')}<fieldset className="ms-choice-field"><legend><HelpLabel label="Text style"/></legend><div className="ms-simple-choices">{[['standard','Normal'],['quote','Quote']].map(([style,label])=><button key={style} type="button" aria-pressed={(p.secondary_style||'standard')===style} onClick={()=>update('secondary_style',style)}>{label}</button>)}</div></fieldset><AlignChoices label="Quote or extra text alignment" value={p.secondary_align==='inherit'||!p.secondary_align?(p.text_align||'left'):p.secondary_align} onChange={v=>update('secondary_align',v)}/></section>:<div className="ms-add-extra"><Button onClick={()=>{setExtraOpen(p.id);update('secondary_style','quote');setFocusRequest({id:p.id,field:'secondary_body'});}}>Add a quote beside this image</Button><Button onClick={()=>{setExtraOpen(p.id);update('secondary_style','standard');setFocusRequest({id:p.id,field:'secondary_body'});}}>Add extra text</Button></div>}</>:<p className="ms-group-empty">This section has no separate quote.</p>;
  if(group==='section')return <><label className="ms-check"><input type="checkbox" aria-label="Show this section" checked={!p.hidden} onChange={e=>update('hidden',!e.target.checked)}/><HelpLabel label="Show this section"/></label><div className="ms-simple-choices"><Button disabled={busy||index===0} onClick={()=>reorder(index-1)}>Move up</Button><Button disabled={busy||index===appState.data.content.length-1} onClick={()=>reorder(index+1)}>Move down</Button></div><button className="ms-remove" type="button" disabled={busy} onClick={deleteSection}>Delete section</button></>;
  if(type==='PressQuote')return <>{textField('quote','Quote text',9)}{['publication','author','date','url'].map(key=>textField(key,{publication:'Publication',author:'Writer',date:'Date',url:'Public source link'}[key]))}</>;
  if(type==='PressCoverage')return <>{['publication','date','format','title'].map(key=>textField(key,{publication:'Publication',date:'Date',format:'Type',title:'Coverage title'}[key]))}{textField('summary','Summary',7)}{textField('link_label','Link wording')}{textField('url','Public source link')}</>;
  if(type==='PressMentions')return <>{textField('heading','Heading')}<label className="ms-field"><HelpLabel label="Publications"/><GrowingTextarea aria-label="Publications" value={(p.mentions||[]).join('\n')} onChange={e=>update('mentions',e.target.value.split(/\r?\n/))}/><small>One publication per line.</small></label></>;
  if(type==='PressKit')return <>{textField('heading','Heading')}{textField('description','Description',7)}{textField('updated','Updated date')}{textField('link_label','Button wording')}{textField('url','Public press kit link')}<small className="ms-field-note">The public button appears after you enter a public https:// link.</small>{textField('file_detail','File detail')}</>;
  return <>
   {['Heading','Text','ImageWithText','ExhibitionHighlight','ContactInvitation','FeaturedWorks'].includes(type)&&textField('heading','Heading')}
   {type==='ExhibitionHighlight'&&['title','venue','dates'].map(key=>textField(key,{title:'Exhibition title',venue:'Venue',dates:'Dates'}[key]))}
   {['Heading','Text','ImageWithText','ExhibitionHighlight','ContactInvitation'].includes(type)&&<>{textField('body',type==='Text'&&p.text_style==='quote'?'Quote text':'Text',type==='ImageWithText'?5:9)}<div className="ms-text-tools"><Button onMouseDown={e=>e.preventDefault()} onClick={addBullet}>Add bullet point</Button><Button onMouseDown={e=>e.preventDefault()} onClick={()=>insertTextLink('body')}>Insert link</Button><Help label="Insert link"/></div><small className="ms-bullet-hint">Press Enter for another point. Press Enter again on an empty point to return to normal text.</small><AlignChoices label="Text alignment" value={p.text_align||'left'} onChange={v=>update('text_align',v)}/></>}
   {type==='Text'&&<><fieldset className="ms-choice-field"><legend><HelpLabel label="Text layout"/></legend><div className="ms-simple-choices">{[['reading','Reading width'],['wide','Wide'],['columns','Two columns']].map(([layout,label])=><button key={layout} type="button" aria-pressed={(p.text_layout||'reading')===layout} onClick={()=>update('text_layout',layout)}>{label}</button>)}</div></fieldset><fieldset className="ms-choice-field"><legend><HelpLabel label="Text style"/></legend><div className="ms-simple-choices">{[['standard','Normal'],['quote','Quote']].map(([style,label])=><button key={style} type="button" aria-pressed={(p.text_style||'standard')===style} onClick={()=>update('text_style',style)}>{label}</button>)}</div></fieldset></>}
   {type==='FeaturedWorks'&&<><label className="ms-field"><HelpLabel label="Works to show"/><select aria-label="Works to show" value={p.selection} onChange={e=>update('selection',e.target.value)}><option value="latest">Latest published works</option><option value="selected">Choose works</option></select></label><label className="ms-field"><HelpLabel label="When a work is clicked"/><select aria-label="When a work is clicked" value={p.link_to||'artwork'} onChange={e=>update('link_to',e.target.value)}><option value="artwork">Open the artwork</option><option value="work">Open the Work page</option></select></label><label className="ms-field"><HelpLabel label="Number of works"/><input aria-label="Number of works" type="number" min="1" max="12" value={p.limit} onChange={e=>update('limit',Number(e.target.value))}/></label>{p.selection==='selected'&&<fieldset className="ms-work-choices"><legend><HelpLabel label="Select published works"/></legend>{p.artwork_ids.filter(id=>!works.some(w=>Number(w.id)===Number(id))).map(id=><label className="ms-check" key={id}><input type="checkbox" checked onChange={()=>confirmRemoveWork(id,()=>update('artwork_ids',p.artwork_ids.filter(v=>v!==id)))}/>No longer published · clear selection</label>)}{works.map(w=><label className="ms-check" key={w.id}><input type="checkbox" checked={p.artwork_ids.includes(Number(w.id))} onChange={e=>{const add=e.target.checked,apply=()=>update('artwork_ids',add?[...p.artwork_ids,Number(w.id)]:p.artwork_ids.filter(v=>v!==Number(w.id)));if(add)apply();else confirmRemoveWork(w.id,apply);}}/>{w.title}</label>)}</fieldset>}</>}
  </>;
 };
 const affected=Object.values(snapshot(draft,appState.data).pages).some(p=>p.content.some(n=>missingMedia(n.props.media)||(n.props.artwork_ids||[]).some(id=>!works.some(w=>Number(w.id)===Number(id)))));
 const pageTitle=pageKey==='home'?'Home':nav?.label||pageKey[0].toUpperCase()+pageKey.slice(1);
 const openInspectorGroup=id=>{setOpenGroup(id);if(id)requestAnimationFrame(()=>{const panel=fieldsRef.current?.querySelector('.ms-inspector-group-body'),controls=fieldsRef.current?.querySelector('.ms-inspector-controls');if(!panel||!controls)return;const offset=panel.getBoundingClientRect().top-(parseFloat(getComputedStyle(controls).top)||0)-controls.getBoundingClientRect().height-12;if(offset<0)window.scrollBy(0,offset);});};
 const inspectorGroups=selected?[
  ...(!['Image','Divider'].includes(selected.type)?[{id:'text',title:'Text'}]:[]),
  ...(['Image','ImageWithText'].includes(selected.type)?[{id:'photo',title:'Photo'}]:[]),
  ...(selected.type==='ImageWithText'?[{id:'quote',title:'Quote'}]:[]),
  {id:'section',title:'This section'}
 ]:[];
 const inspector=selected?<aside className="ms-inspector" aria-label="Edit page content" ref={fieldsRef} inert={busy||undefined}>
  <header className="ms-inspector-heading"><strong>{sectionLabel(selected)}</strong><small>Section {index+1} of {appState.data.content.length}</small></header>
  <div className="ms-inspector-controls">{inspectorGroups.map(({id,title})=><InspectorGroup key={id} id={id} title={title} summary={groupSummary(selected,id,index,appState.data.content.length)} open={openGroup===id} onOpen={openInspectorGroup}/>)}</div>
  {inspectorGroups.some(group=>group.id===openGroup)&&<div className="ms-inspector-group-body" id={'group-'+openGroup} role="region" aria-labelledby={'group-heading-'+openGroup}>{sectionFields(openGroup)}</div>}
 </aside>:<aside className="ms-inspector ms-inspector-empty"><h2>Choose a section</h2><p>Click anything on the page or choose a section from the left.</p></aside>;
 const rail=<SectionRail sections={appState.data.content} selectedId={selected?.props.id} onSelect={i=>{select(i);if(mobile){setDrawerView('settings');setDrawerOpen(true)}else if(railCollapsed)setDrawerOpen(false)}} onReorder={reorderFrom} onAdd={openChooser}/>;
 const templates=<TemplateChoices designTokens={boot.design_tokens||{}} design={boot.design} original={boot.original_layout} page={pageKey} data={cleanPage(appState.data)} mediaUrl={mediaUrl} works={works} contact={pageKey==='contact'&&draft.settings.contact_form_enabled!==false} busy={busy} onPreview={choice=>action('preview',choice)}/>;
 const pageTools=<aside className="ms-page-tools"><EditorTabs items={[{id:'sections',label:'Sections'},{id:'templates',label:'Templates'}]} value={railView} onChange={setRailView} label="Page editing tools"/><div role="tabpanel" id={'ms-panel-'+railView} aria-labelledby={'ms-tab-'+railView}>{railView==='sections'?rail:templates}</div></aside>;
 const applyTemplate=()=>{if(!templatePreview||busy)return;dispatch({type:'setData',data:applyPageTemplate(cleanPage(current.current.data),templatePreview.id,boot.original_layout),recordHistory:true});setPreview('');setTemplatePreview(null);setDrawerOpen(false);setStatus('Layout applied. Use Undo to restore the previous layout. Save draft or publish when ready.');};
 const visibleStatus=busy?status:dirty?'Unsaved changes':status||'No unsaved changes';
 return <div className="ms-editor" aria-busy={busy}>
  <EditorToolbar pageTitle={pageTitle} status={visibleStatus} changedCount={changedCount} busy={busy} canUndo={undoState.index>0} canRedo={undoState.index<undoState.length-1} onUndo={()=>historyStep('back')} onRedo={()=>historyStep('forward')} onPreview={()=>action('preview')} onSave={()=>action('save')} onPublish={()=>action('publish')}/>
  {pageKey==='contact'&&<div className="ms-contact-options" inert={busy||undefined}>
   <div className="ms-switch-card">
    <label className="set-toggle"><input type="checkbox" aria-label="Show contact form" checked={draft.settings.contact_form_enabled!==false} onChange={e=>contactUpdate('contact_form_enabled',e.target.checked)}/><span className="set-toggle-track" aria-hidden="true"><span/></span></label>
    <div className="ms-switch-text">
     <span className="ms-switch-title"><button type="button" className="ms-switch-link" aria-expanded={contactOptions} onClick={()=>setContactOptions(!contactOptions)}>Contact form: {draft.settings.contact_form_enabled!==false?'On':'Off'}</button> <Help label="Contact form"/></span>
     <small>Visitors send you a message from your website.</small>
     {contactOptions&&<label className="ms-field">Form heading<input aria-label="Form heading" maxLength={80} value={draft.settings.contact_form_heading??'Send a message'} onChange={e=>contactUpdate('contact_form_heading',e.target.value)}/></label>}
    </div>
   </div>
  </div>}
  {nav&&<div className="ms-menu-fields" inert={busy||undefined}><label><HelpLabel label="Name in your website menu"/><input aria-label="Name in your website menu" maxLength={24} value={nav.label} onChange={e=>navUpdate('label',e.target.value)}/></label><label className="ms-check"><input type="checkbox" aria-label="Visible in your website menu" checked={nav.visible} onChange={e=>navUpdate('visible',e.target.checked)}/><HelpLabel label="Visible in your website menu"/></label></div>}
  {error&&<p role="alert" className="ms-editor-error">{error}</p>}{affected&&<p className="ms-reference-notice">An image is no longer available. Select its section to replace or remove it.</p>}
  {railCollapsed&&<button type="button" className="ms-open-drawer" onClick={()=>{setDrawerView('sections');setDrawerOpen(true)}}>{mobile?'Edit page':'Sections & templates'}</button>}
  <div className="ms-editor-workspace" inert={busy||undefined}>
   {!railCollapsed&&pageTools}
   <div className="ms-page-canvas"><div className={'ms-editor-frame'+(boot.design_css?' has-design-sheet':'')}><ContactHeadingContext.Provider value={{heading:draft.settings.contact_form_heading??'Send a message',onChange:value=>contactUpdate('contact_form_heading',value)}}><LayoutPreviewContext.Provider value={railView==='templates'||(drawerOpen&&drawerView==='templates')}><Render config={config} data={appState.data}/></LayoutPreviewContext.Provider></ContactHeadingContext.Provider>{!appState.data.content.length&&<div className="ms-empty-page"><h2>Make this page yours</h2><p>Start with a considered layout and make it your own.</p><Button onClick={()=>openChooser(0)}>Add the first section</Button></div>}</div></div>
   {!mobile&&inspector}
  </div>
  <EditorDrawer settings={mobile} open={drawerOpen} view={drawerView} onView={setDrawerView} onClose={()=>setDrawerOpen(false)}><div role="tabpanel" id={'ms-panel-'+drawerView} aria-labelledby={'ms-tab-'+drawerView} inert={busy||undefined}>{drawerView==='sections'?rail:drawerView==='templates'?templates:inspector}</div></EditorDrawer>
  <dialog ref={chooserDialog} className="ms-section-dialog" onCancel={()=>setChooser(false)}><div className="ms-fields-heading"><div><h2>Add a section</h2><p>Choose a ready-made layout, then replace the starter content on the page.</p></div><Button onClick={()=>setChooser(false)}>Close</Button></div><div className="ms-section-choices">{layouts.map(choice=><button className="ms-section-choice" type="button" disabled={busy} key={choice.id} onClick={()=>add(choice)}><div className={'ms-choice-art preview-'+choice.preview} style={boot.design_tokens||{}}><span className="ms-layout-photo"/><div className="ms-layout-copy"><strong>{choice.label}</strong><i/><i/><i/></div></div><div className="ms-choice-description"><strong>{choice.label}</strong><p>{choice.description}</p></div></button>)}</div></dialog>
  {linkEditor&&<LinkDialog key={linkEditor.id+linkEditor.key+linkEditor.start} link={linkEditor} onApply={commitTextLink} onRemove={removeTextLink} onClose={closeTextLink}/>}
  <dialog ref={previewDialog} className="ms-full-preview" onCancel={()=>setPreview('')}><div className="ms-preview-bar"><div><strong>{templatePreview?templatePreview.name:'Your website preview'}</strong><small>{templatePreview?'Gray images show the layout. Your saved images remain unchanged.':'Includes unsaved edits. Nothing is saved or published.'}</small></div><div className="ms-preview-devices"><Button aria-pressed={previewSize==='desktop'} onClick={()=>setPreviewSize('desktop')}>Desktop</Button><Button aria-pressed={previewSize==='phone'} onClick={()=>setPreviewSize('phone')}>Phone</Button></div>{templatePreview&&<Button className="set-btn ms-template-apply" onClick={applyTemplate}>Use this layout</Button>}<Button onClick={()=>{setPreview('');setTemplatePreview(null)}}>{templatePreview?'Cancel':'← Back to editing'}</Button></div><div className={'ms-preview-stage preview-'+previewSize}>{preview&&<iframe title="Your website preview" src={preview} sandbox="allow-same-origin allow-scripts allow-popups"/>}</div></dialog>
 </div>;

}
for(const href of [boot.public_css,boot.layouts_css,boot.design_css].filter(Boolean)){const css=document.createElement('link');css.rel='stylesheet';css.href=href;document.head.appendChild(css);}
function App(){return <Puck config={config} data={boot.site.draft.pages[pageKey]} iframe={{enabled:false}} permissions={{edit:true,insert:true,drag:false,delete:true,duplicate:false}} overrides={{actionBar:()=> <></>,componentOverlay:({children})=><>{children}</>}}><Editor/></Puck>;}
createRoot(document.getElementById('microsite-editor')).render(<App/>);
