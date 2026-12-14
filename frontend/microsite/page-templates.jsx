import React from 'react';
import {pageTemplates,applyPageTemplate,originalPageLayout,designReset} from './page-templates.mjs';

export function EditorTabs({items,value,onChange,label}){
 return <div className="ms-editor-tabs" role="tablist" aria-label={label}>{items.map(({id,label})=><button type="button" role="tab" key={id} id={'ms-tab-'+id} aria-controls={'ms-panel-'+id} aria-selected={value===id} tabIndex={value===id?0:-1} onClick={()=>onChange(id)} onKeyDown={event=>{const index=items.findIndex(item=>item.id===id);let next;if(event.key==='ArrowRight')next=(index+1)%items.length;else if(event.key==='ArrowLeft')next=(index+items.length-1)%items.length;else if(event.key==='Home')next=0;else if(event.key==='End')next=items.length-1;else return;event.preventDefault();onChange(items[next].id);event.currentTarget.parentElement.children[next].focus();}}>{label}</button>)}</div>;
}

function MiniPage({data,id,original,works,contact,page}){
 const nodes=applyPageTemplate(data,id,original).content.filter(node=>!node.props.hidden);
 const shown=id==='home-letterbox'?nodes.slice(0,1):nodes;
 const form=contact&&!(page==='contact'&&id==='folio');
 const copy=(secondary=false)=><div className={'ms-mini-copy'+(secondary?' ms-mini-secondary':'')}><strong/><i/><i/><i/></div>;
 return <div className={'ms-template-mini mini-'+id+' mini-page-'+page} aria-hidden="true"><div className="ms-mini-header"><b/><span><i/><i/><i/></span></div><div className="ms-mini-content">{shown.map(node=>{
  const p=node.props;
  const count=p.selection==='selected'?p.artwork_ids.length:works.length;
  return <div key={p.id} className={'ms-mini-block mini-'+node.type+(p.position?' mini-image-'+p.position:'')+(p.text_style==='quote'?' mini-quote':'')}>
   {['Image','ImageWithText'].includes(node.type)&&<div className="ms-mini-photo"></div>}
   {node.type==='FeaturedWorks'?<><div className="ms-mini-section-title"/><div className="ms-mini-works">{Array.from({length:Math.min(count,p.limit||10,6)},(_,i)=><span key={i}><b/><i/></span>)}</div></>:node.type!=='Image'&&<div className="ms-mini-copy-stack">{copy()}{(p.secondary_heading||p.secondary_body)&&copy(true)}</div>}
  </div>;
 })}{form&&<div className="ms-mini-form"><span/><span/><span/></div>}</div>{!nodes.length&&<div className="ms-mini-empty"><i/><i/><i/></div>}{page==='contact'&&id==='folio'&&<div className="ms-mini-email"/>}<div className="ms-mini-footer"/></div>;
}

export function TemplateChoices({page,data,original,mediaUrl,works,contact,busy,onPreview,designTokens,design}){
 const baseline=originalPageLayout(data,original);
 const [restore,...catalog]=pageTemplates(page,baseline);
 const reset=designReset(page,design);
 const choices=reset?catalog.filter(choice=>choice.id!==reset.id):catalog;
 return <div className="ms-template-choices"><p>Choose the arrangement. Colors, fonts and navigation come from Site design.</p>{!data.content.length&&<p>Add sections to see these layouts.</p>}{reset&&<button type="button" className="ms-template-reset" disabled={busy} onClick={()=>onPreview(reset)} aria-label={'Preview '+reset.name+', reset to the design original'}><span className="ms-template-reset-tag">Reset</span><MiniPage data={data} id={reset.id} original={baseline} works={works} contact={contact} page={page}/><span className="ms-template-caption"><strong>{reset.name}</strong><small>{reset.description}</small><span>Preview layout →</span></span></button>}{choices.map(choice=><button type="button" className="ms-template-card" disabled={busy} key={choice.id} onClick={()=>onPreview(choice)} aria-label={'Preview '+choice.name}><MiniPage data={data} id={choice.id} original={baseline} works={works} contact={contact} page={page}/><span className="ms-template-caption"><strong>{choice.name}</strong><small>{choice.description}</small><span>Preview layout →</span></span></button>)}{restore&&<button type="button" className="ms-template-restore" disabled={busy} onClick={()=>onPreview(restore)}>{reset&&restore.name==='Original layout'?'Preview your layout from before templates →':'Preview '+restore.name.toLowerCase()+' →'}</button>}<small className="ms-template-note">Layout previews use gray image placeholders. Your saved images and artwork links are preserved.</small></div>;
}
