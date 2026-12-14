// Email links (owner rule, 5 Oct 2026): any words can link to an email address. The Insert link box accepts mailto: and one plain address.
// No special email switch is needed, and a mailto: link never opens in a new tab. The server applies the same rule (see the PHP test).
import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import {fileURLToPath} from 'node:url';
import {linkUrl,emailLink,moveLinks,linkParts} from '../frontend/microsite/text-links.mjs';
const cases=JSON.parse(readFileSync(fileURLToPath(new URL('./fixtures/email-link-cases.json',import.meta.url)),'utf8'));
let checks=0;const check=(actual,expected,label)=>{assert.equal(actual,expected,label);checks++;};
for(const item of cases.accepted)check(linkUrl(item.input),item.stored,'accepted: '+JSON.stringify(item.input));
for(const input of cases.rejected)check(linkUrl(input),null,'rejected: '+JSON.stringify(input));
for(const item of cases.web_still_works)check(linkUrl(item.input),item.stored,'web address still works: '+item.input);
for(const input of cases.still_refused)check(linkUrl(input),null,'still refused: '+input);
check(emailLink('mailto:alex@example.com'),'mailto:alex@example.com','emailLink keeps a mailto: address');
check(emailLink('https://example.com'),null,'emailLink is only for email');
check(emailLink(42),null,'emailLink ignores what is not text');
// An email link behaves like any other link inside the words.
const mail={start:6,end:10,url:'mailto:alex@example.com'};
assert.deepEqual(linkParts('Write Alex now',0,[mail]),[{text:'Write '},{text:'Alex',url:'mailto:alex@example.com',index:0},{text:' now'}]);checks++;
assert.deepEqual(moveLinks('Write Alex now','Please write Alex now',[mail]),[{...mail,start:13,end:17}]);checks++;
console.log('PASS microsite_email_links_test: '+checks+' checks');
