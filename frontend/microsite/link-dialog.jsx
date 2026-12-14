import React,{useEffect,useRef,useState} from 'react';
import {linkUrl} from './text-links.mjs';
export default function LinkDialog({link,onApply,onRemove,onClose}){
 const dialog=useRef(null),[label,setLabel]=useState(link.label),[url,setUrl]=useState(link.url),[error,setError]=useState('');
 useEffect(()=>{dialog.current.showModal();},[]);
 const submit=e=>{e.preventDefault();const address=linkUrl(url);
  if(!label.trim()||label.length>500||/[\r\n]/.test(label)){setError('Enter a few words on one line for your link.');return;}
  if(!address){setError('Enter a web address, such as https://example.com, or an email link, such as mailto:you@example.com.');return;}
  const result=onApply(label,address);if(result)setError(result);
 };
 return <dialog ref={dialog} className="ms-link-dialog" aria-labelledby="ms-link-title" onCancel={onClose}><form onSubmit={submit}>
  <h2 id="ms-link-title">{link.index>=0?'Edit link':'Insert link'}</h2>
  <label>Text to show<input autoFocus={!link.label} aria-label="Text to show" maxLength={500} value={label} onChange={e=>setLabel(e.target.value)}/></label>
  <label>Web address<input autoFocus={!!link.label} aria-label="Web address" type="text" inputMode="url" autoCapitalize="none" spellCheck={false} maxLength={2048} placeholder="https://" value={url} onChange={e=>setUrl(e.target.value)}/></label>
  <p>Paste a public lookbook link or another web address. For an email link, type mailto: and then your address.</p>
  {error&&<p role="alert" className="ms-editor-error">{error}</p>}
  <div className="ms-link-actions">{link.index>=0&&<button type="button" className="set-btn ms-link-remove" onClick={onRemove}>Remove link</button>}<button type="button" className="set-btn" onClick={onClose}>Cancel</button><button type="submit" className="set-btn ms-publish-action">{link.index>=0?'Save link':'Insert link'}</button></div>
 </form></dialog>;
}
