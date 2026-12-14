// Plain copy stays plain. Links use Unicode-character ranges, shared with PHP.
// An email link is mailto: and one plain address, nothing else. PHP applies the same rule (microsite_email_link_url).
const EMAIL=/^[A-Za-z0-9._%+'-]{1,64}@(?:[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?\.)+[A-Za-z]{2,63}$/;
export function emailLink(value){
 if(typeof value!=='string')return null;
 const address=value.trim().replace(/^mailto:/i,'');
 return address.length<=320&&EMAIL.test(address)?'mailto:'+address:null;
}
export function linkUrl(value){
 if(typeof value!=='string'||/[\s\\\u0000-\u001f\u007f]/u.test(value.trim()))return null;
 let raw=value.trim();if(!raw||raw.length>2048||raw.startsWith('//'))return null;
 // mailto:you@example.com, or just you@example.com, is an email link. Anything else with an @ in a web address is left to the web rules below.
 if(/^mailto:/i.test(raw)||/^[^\s@:/?#]+@[^\s@:/?#]+$/.test(raw))return emailLink(raw);
 if(!/^[a-z][a-z0-9+.-]*:/i.test(raw))raw='https://'+raw;
 try{const url=new URL(raw);return ['https:','http:'].includes(url.protocol)&&url.hostname&&url.hostname.includes('.')&&!url.username&&!url.password?url.href:null;}catch{return null;}
}
export function moveLinks(before,after,links=[]){
 const a=[...before],b=[...after];let start=0,end=a.length,next=b.length;
 while(start<end&&start<next&&a[start]===b[start])start++;
 while(end>start&&next>start&&a[end-1]===b[next-1]){end--;next--;}
 if(start===end&&start===next)return links;
 const delta=next-end;
 return links.flatMap(link=>{
  let s=link.start,e=link.end;
  if(end<=s){s+=delta;e+=delta;}
  else if(start>=e){}
  else if(start<=s&&end>=e)return [];
  else {
   const label=a.slice(s,e).join(''),region=b.slice(Math.min(s,start),Math.max(next,e+delta)).join(''),found=region.indexOf(label);
   if(found>=0&&region.indexOf(label,found+label.length)<0){s=Math.min(s,start)+[...region.slice(0,found)].length;e=s+[...label].length;}
   else {s=s<=start?s:next;e=e>=end?e+delta:start;}
  }
  return e>s&&!/[\r\n]/.test(b.slice(s,e).join(''))?[{...link,start:s,end:e}]:[];
 });
}
export function linkParts(text,start,links=[]){
 const chars=[...text],end=start+chars.length,parts=[];let cursor=start;
 links.forEach((link,index)=>{const from=Math.max(start,link.start),to=Math.min(end,link.end);if(to<=from||from<cursor)return;
  if(from>cursor)parts.push({text:chars.slice(cursor-start,from-start).join('')});
  parts.push({text:chars.slice(from-start,to-start).join(''),url:link.url,index});cursor=to;
 });
 if(cursor<end)parts.push({text:chars.slice(cursor-start).join('')});
 return parts;
}
