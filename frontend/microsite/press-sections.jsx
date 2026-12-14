import React from 'react';
import {publicPressUrl} from './editor-model.mjs';

export const pressLabels={PressQuote:'Featured quotation',PressCoverage:'Coverage item',PressMentions:'Publication mentions',PressKit:'Press kit'};
export const pressDefaults={
 PressQuote:{quote:'',publication:'',author:'',date:'',url:''},
 PressCoverage:{publication:'',date:'',format:'Review',title:'',summary:'',link_label:'Read the piece',url:''},
 PressMentions:{heading:'Also written about in',mentions:[]},
 PressKit:{heading:'Press kit',description:'',updated:'',link_label:'Open press kit',url:'',file_detail:''}
};
export function PressCanvas({type,props:p}){
 if(type==='PressQuote')return <section className="artist-press-quote"><blockquote>“{p.quote||'Add a memorable quotation.'}”</blockquote><p className="artist-press-meta"><cite>{p.publication}</cite>{p.author&&<span>{p.author}</span>}{p.date&&<span>{p.date}</span>}</p></section>;
 if(type==='PressCoverage')return <article className="artist-press-coverage"><div className="artist-press-source"><strong>{p.publication||'Publication name'}</strong><small>{[p.date,p.format].filter(Boolean).join(' · ')}</small></div><div><h2>{p.title||'Coverage title'}</h2><p>{p.summary||'Describe this coverage.'}</p>{publicPressUrl(p.url)&&<span className="artist-press-link">{p.link_label||'Read more'}</span>}</div></article>;
 if(type==='PressMentions')return <section className="artist-press-mentions"><h2>{p.heading}</h2><ul>{(p.mentions||[]).map((name,i)=><li key={i}>{name}</li>)}</ul></section>;
 return <section className="artist-press-kit"><div><h2>{p.heading||'Press kit'}</h2><p>{p.description||'Describe what is included.'}</p>{p.updated&&<small>Updated {p.updated}</small>}</div>{publicPressUrl(p.url)&&<span className="artist-press-kit-action">{p.link_label||'Open press kit'} {p.file_detail&&<small>{p.file_detail}</small>}</span>}</section>;
}
