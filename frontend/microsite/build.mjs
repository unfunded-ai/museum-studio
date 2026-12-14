import {build} from 'esbuild';
import {readFile,writeFile} from 'node:fs/promises';
import {editorDesignCss} from './design-css.mjs';
await build({entryPoints:['editor.jsx'],bundle:true,minify:true,outfile:'../../public/assets/microsite-editor.js',loader:{'.woff2':'file'}});
await build({entryPoints:['page-compositions.css'],bundle:true,minify:true,outfile:'../../public/assets/microsite-layouts.css'});
// The Studio shell supplies Inter. Puck's redundant remote import is blocked
// by Studio's CSP and must not create a failed request in the actual editor.
const cssPath='../../public/assets/microsite-editor.css';
const css=await readFile(cssPath,'utf8');
await writeFile(cssPath,css.replace(/@import\s*["']https:\/\/rsms\.me\/inter\/inter\.css["'];/g,''));
// The editor shows a design's own stylesheet too, so the canvas wears the same look as the website (see design-css.mjs).
const designCss=await readFile('../../public/assets/microsite-fine-type.css','utf8');
await writeFile('../../public/assets/microsite-fine-type-editor.css',editorDesignCss(designCss));
