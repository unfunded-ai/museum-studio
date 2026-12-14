import React,{useLayoutEffect,useRef} from 'react';

function useGrowingField(ref,value){
 useLayoutEffect(()=>{const node=ref.current;if(!node)return;let width=0;const grow=()=>{node.style.height='0px';const style=getComputedStyle(node);node.style.height=(node.scrollHeight+parseFloat(style.borderTopWidth||0)+parseFloat(style.borderBottomWidth||0))+'px';};grow();const observer=new ResizeObserver(()=>{if(node.clientWidth!==width){width=node.clientWidth;grow();}});observer.observe(node);return()=>observer.disconnect();},[value]);
}
export function GrowingTextarea(props){const ref=useRef(null);useGrowingField(ref,props.value);return <textarea {...props} ref={ref}/>;}

export default function InlineTextField({field,value='',multiline=false,maxLength,placeholder,onChange,onFocus,onBlur,onKeyDown,autoFocus=false,ariaLabel}){
 const ref=useRef(null);
 useGrowingField(ref,value);
 const props={ref,'data-inline-field':field,'data-field':field,value,maxLength,placeholder,onFocus,onBlur,onKeyDown:e=>{if(!multiline&&e.key==='Enter')e.preventDefault();onKeyDown?.(e)},autoFocus,onClick:e=>e.stopPropagation(),onChange:e=>onChange(e.target.value),'aria-label':ariaLabel|| (field==='heading'?'Heading':field==='secondary_body'?'Quote text':'Text')};
 return <textarea className={'ms-inline-field '+(multiline?'ms-inline-area':'ms-inline-heading')} rows="1" {...props}/>;
}
