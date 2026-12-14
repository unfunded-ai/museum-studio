import assert from 'node:assert/strict';
import {countPageChanges,sectionSummary,groupSummary,reorderSections,starterLayouts,publicPressUrl} from '../frontend/microsite/editor-model.mjs';
const content=[{type:'Text',props:{id:'a',body:'One\n\nTwo',heading:'First'}},{type:'Image',props:{id:'b',hidden:true,image_fit:'natural',image_width:75}}];
const draft={pages:{about:{content}},navigation:[],settings:{}};
assert.equal(countPageChanges(draft,structuredClone(draft),'about'),0);
const moved=reorderSections(content,0,1);assert.equal(content[0].props.id,'a');assert.equal(moved[0].props.id,'b');assert.equal(countPageChanges(draft,{...draft,pages:{about:{content:moved}}},'about'),1);
const edited=structuredClone(draft);edited.pages.about.content[0].props.body='Changed';assert.equal(countPageChanges(draft,edited,'about'),1);
edited.navigation.push({page:'about',visible:false});assert.equal(countPageChanges(draft,edited,'about'),2);
assert.deepEqual(reorderSections(content,-1,2),content);
assert.equal(sectionSummary(content[1],1,2).hidden,true);assert.equal(sectionSummary(content[0],0,2).title,'First');
assert.match(groupSummary(content[0],'text'),/2 paragraphs/);assert.match(groupSummary(content[1],'photo'),/75%.*natural/);
assert.equal(starterLayouts('about').length,7);assert.equal(starterLayouts('press').length,4);
assert.deepEqual(starterLayouts('about'),starterLayouts('about'),'chooser does not manufacture random IDs before insertion');
console.log('PASS change counts, immutable reorder, summaries and named layout models');

for(const value of ['', 'http://example.com', 'https://user:pass@example.com', 'https://', 'javascript:alert(1)', 'https://example.com/a b'])assert.equal(publicPressUrl(value),null);
assert.equal(publicPressUrl('https://example.com/press.pdf'),'https://example.com/press.pdf');
assert.equal(groupSummary({type:'PressKit',props:{url:'http://example.com'}},'text'),'Add a public link');
