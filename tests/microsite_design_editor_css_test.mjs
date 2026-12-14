// A design's own stylesheet in the editor (owner rule, 5 Oct 2026: the editor must show the same page as the live website).
// The website reads the stylesheet as written. The editor reads a copy made from it at build time, where <main>, widths measured against the window
// and "when the window is narrower than N" are swapped for their editing-area equivalents. This test checks the swap and that the copy in the repository
// is exactly what the build makes, for every stylesheet that has a copy.
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import {fileURLToPath} from 'node:url';
import {editorDesignCss} from '../frontend/microsite/design-css.mjs';

const root=path.resolve(path.dirname(fileURLToPath(import.meta.url)),'..');
let checks=0;const check=(ok,label)=>{assert(ok,label);checks++;console.log('PASS '+label);};

// 1. The three swaps, one at a time.
check(editorDesignCss('.a>main{x:1}')==='.a>.artist-page-content{x:1}','the page frame <main> becomes the page content box');
check(editorDesignCss('.a main>*+*{x:1}')==='.a .artist-page-content .artist-page-item+*{x:1}','a section directly inside <main> becomes a section inside the page content box');
check(editorDesignCss('.artist-page-heading+main{x:1}')==='.artist-page-heading+.artist-page-content{x:1}','a rule that follows the heading keeps working');
check(editorDesignCss('.a:is(main,.b){x:1}')==='.a:is(.artist-page-content,.b){x:1}','<main> inside a list of selectors is swapped too');
check(editorDesignCss('.domain{x:1}.main-menu{x:1}#main{x:1}.a-main{x:1}')==='.domain{x:1}.main-menu{x:1}#main{x:1}.a-main{x:1}','names that merely contain "main" are left alone');
check(editorDesignCss('@media(max-width:700px){.a{x:1}}')==='@container (max-width:700px){.a{x:1}}','"when the window is narrower than N" becomes "when the page box is narrower than N"');
check(editorDesignCss('@media (min-width:701px){.a{x:1}}')==='@container (min-width:701px){.a{x:1}}','a minimum width is swapped the same way');
check(editorDesignCss('@media(prefers-reduced-motion:reduce){.a{x:1}}')==='@media(prefers-reduced-motion:reduce){.a{x:1}}','a query that is not about width stays as it is');
check(editorDesignCss('.a{font-size:clamp(26px,2.4vw,38px);margin:.5vw 100vw}')==='.a{font-size:clamp(26px,2.4cqw,38px);margin:.5cqw 100cqw}','widths measured against the window are measured against the page box');
check(editorDesignCss('.a{height:100vh;min-height:49.1svh}')==='.a{height:100vh;min-height:49.1svh}','heights measured against the window are left alone');
const sample='@media(max-width:700px){main>*{padding:2vw}.b+main{margin:0}}.c{width:50vw}';
check(editorDesignCss(editorDesignCss(sample))===editorDesignCss(sample),'making the copy twice gives the same copy');

// 2. Every stylesheet that has an editor copy: the copy is what the build makes, and nothing in it still refers to the window or to <main>.
const assets=path.join(root,'public/assets');
const copies=fs.readdirSync(assets).filter(name=>name.endsWith('-editor.css')&&name!=='microsite-editor.css'&&fs.existsSync(path.join(assets,name.replace(/-editor\.css$/,'.css'))));
check(copies.length>=1,'at least one design stylesheet has an editor copy ('+copies.join(', ')+')');
for(const copy of copies){
 const original=fs.readFileSync(path.join(assets,copy.replace(/-editor\.css$/,'.css')),'utf8'),made=fs.readFileSync(path.join(assets,copy),'utf8');
 check(made===editorDesignCss(original),copy+': is exactly what the build makes from the website stylesheet');
 const code=made.replace(/\/\*[\s\S]*?\*\//g,'');
 check(!/@media\s*\(\s*(min|max)-width/.test(code),copy+': no rule still waits for the window to be a certain width');
 check(!/[\d.]vw\b/.test(code),copy+': no size is still measured against the window width');
 check(!/(^|[^\w.#:-])main(?![\w-])/.test(code.replace(/\[[^\]]*\]/g,'').replace(/"[^"]*"/g,'')),copy+': no rule still names <main>');
 check(/@container \((min|max)-width:\d+px\)/.test(code),copy+': the width rules now follow the page box');
}
console.log('PASS microsite_design_editor_css_test: '+checks+' checks');
