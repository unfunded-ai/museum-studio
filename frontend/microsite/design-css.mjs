// A design can have a stylesheet of its own (Spatial Restraint does). That stylesheet is written for the website, where the page is the whole
// browser window and the page frame is a <main> element with each section directly inside it. The editor draws the same page in a narrower
// box beside the settings, with each section inside an editing layer. So the editor reads the design's stylesheet with three things swapped,
// and every other rule stays exactly as the website has it:
//   1. <main> and its direct sections become the page content box and its sections;
//   2. widths measured against the window (vw) are measured against the page box instead (cqw);
//   3. "when the window is narrower than N" becomes "when the page box is narrower than N".
// The result is written next to the original at build time (build.mjs), so the two can never drift apart.
export function editorDesignCss(css){
 return css
  .replace(/@media\s*\(\s*(min|max)-width\s*:\s*(\d+(?:\.\d+)?px)\s*\)/g,'@container ($1-width:$2)')
  .replace(/(\d|\.)vw\b/g,'$1cqw')
  .replace(/(^|[^\w.#:-])main>\*/g,'$1.artist-page-content .artist-page-item')
  .replace(/(^|[^\w.#:-])main(?![\w-])/g,'$1.artist-page-content');
}
