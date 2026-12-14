(() => {
  'use strict';
  const palettes=JSON.parse(document.querySelector('[name=palette]')?.dataset.palettes||'{}');
  const paletteBackground=key=>palettes[key]?.background||'#ffffff';
  const designForm=document.getElementById('microsite-design-form');
  // Reveal a collapsed section before the browser focuses an invalid field.
  designForm?.addEventListener('invalid',event=>{
    const section=event.target.closest('details.ms-design-accordion,details.ms-preset-accordion');
    if(section)section.open=true;
  },true);
  const designCards=[...document.querySelectorAll('[data-site-design]')];
  const previewDialog=document.querySelector('.ms-preset-preview-dialog');
  let previewRequest=null,previewTrigger=null;
  const closePresetPreview=()=>{previewRequest?.abort();previewDialog.close();previewDialog.querySelector('iframe').removeAttribute('src');previewTrigger?.focus();};
  document.querySelector('[data-close-preset-preview]')?.addEventListener('click',closePresetPreview);
  previewDialog?.addEventListener('cancel',event=>{event.preventDefault();closePresetPreview();});
  document.querySelectorAll('[data-preview-device]').forEach(button=>button.addEventListener('click',()=>{
    previewDialog.classList.toggle('is-phone',button.dataset.previewDevice==='phone');
    previewDialog.querySelectorAll('[data-preview-device]').forEach(item=>item.setAttribute('aria-pressed',String(item===button)));
  }));
  document.querySelectorAll('[data-preset-preview]').forEach(button=>button.addEventListener('click',async()=>{
    const card=designCards.find(item=>item.dataset.siteDesign===button.dataset.presetPreview);
    const data=new FormData(designForm),selected=card.getAttribute('aria-pressed')==='true';
    data.set('action','design-preview');data.set('design_intent','draft');
    if(!selected){for(const [key,value] of Object.entries(JSON.parse(card.dataset.designSettings))){if(typeof value==='boolean'){if(value)data.set(key,'1');else data.delete(key);}else data.set(key,value);}data.set('apply_design_layouts',card.dataset.siteDesign);}
    previewTrigger=button;previewRequest?.abort();previewRequest=new AbortController();
    const message=previewDialog.querySelector('[data-preset-preview-message]'),frame=previewDialog.querySelector('iframe');
    document.getElementById('ms-preset-preview-title').textContent=card.querySelector('strong').textContent;
    message.hidden=false;message.textContent='Opening preview…';frame.removeAttribute('src');previewDialog.showModal();
    try{
      const response=await fetch(designForm.getAttribute('action'),{method:'POST',credentials:'same-origin',body:data,signal:previewRequest.signal});
      const result=await response.json();if(!response.ok||!result.ok)throw Error(result.error||'The preview could not be opened. Please try again.');
      frame.src=result.preview_url;message.hidden=true;
    }catch(error){if(error.name!=='AbortError'){message.textContent=error instanceof SyntaxError?'Your session may have expired. Reload Site design to try again.':error.message;}}
  }));
  let beforeDesignChoice=null;
  const readDesignValues=()=>Object.fromEntries(Object.keys(JSON.parse(designCards[0].dataset.designSettings)).map(name=>{
    const fields=[...designForm.querySelectorAll('[name="'+name+'"]')];
    if(fields[0]?.type==='checkbox')return [name,fields[0].checked];
    return [name,(fields.find(field=>field.type!=='radio'||field.checked)||{}).value];
  }));
  document.querySelectorAll('[data-site-design]').forEach(card=>card.addEventListener('click',()=>{
    if(!designForm)return;
    if(card.getAttribute('aria-pressed')==='true')return;
    const using=card.dataset.currentDesign==='true';
    if(using&&!beforeDesignChoice)return;
    if(!using&&!beforeDesignChoice)beforeDesignChoice=readDesignValues();
    const settings=using?beforeDesignChoice:JSON.parse(card.dataset.designSettings);
    designForm.querySelector('[name=apply_design_layouts]').value=using?'':card.dataset.siteDesign;
    for(const [name,value] of Object.entries(settings)){
      const fields=[...designForm.querySelectorAll('[name="'+name+'"]')];
      for(const field of fields){
        if(field.type==='radio')field.checked=field.value===value;
        else if(field.type==='checkbox')field.checked=value===true||value==='1'||value==='true';
        else field.value=value;
        field.dispatchEvent(new Event('input',{bubbles:true}));
        field.dispatchEvent(new Event('change',{bubbles:true}));
      }
    }
    designCards.forEach(item=>{
      item.setAttribute('aria-pressed',String(item===card));
      item.querySelector('[data-design-card-status]').textContent=item.dataset.currentDesign==='true'?'Currently using':item===card?'Selected — save to use':'Use this design';
    });
    document.querySelector('[data-design-selection]').textContent=using?'Keeping your current design and page layouts, including adjustments made before choosing another design.':card.querySelector('strong').textContent+' selected. Save as draft to apply its style and starting page layouts. You can change individual page layouts afterward.'+(card.dataset.siteDesign==='panorama'?' Its Home page shows one image; other Home sections stay available in the page editor.':'');
    if(using)beforeDesignChoice=null;
  }));
  const logoFile=document.querySelector('[name=logo_file]');
  if(logoFile){
    let localLogo=null;
    const saved=document.querySelector('.ms-saved-logo img')?.getAttribute('src')||'';
    const updateHeader=()=>{
      const showLogo=document.querySelector('[name=header]:checked')?.value==='logo',src=localLogo||saved;
      document.querySelectorAll('[data-header-name]').forEach(el=>el.hidden=showLogo);
      document.querySelectorAll('[data-header-logo]').forEach(el=>{el.hidden=!showLogo||!src;if(src)el.src=src;else el.removeAttribute('src');});
      document.querySelectorAll('[data-header-placeholder]').forEach(el=>el.hidden=!showLogo||!!src);
      document.querySelectorAll('[data-header-logo-wrap]').forEach(el=>el.hidden=!showLogo||!src);
      const preview=document.querySelector('.ms-header-live');
      if(preview){
        const value=name=>document.querySelector('[name='+name+']')?.value;
        const size=value('header_size')||'medium',position=document.querySelector('[name=navigation_alignment]:checked')?.value||'right';
        const sizes={small:['22px','60px','18px','32px'],medium:['26px','69px','24px','40px'],large:['clamp(28px, 3vw, 34px)','88px','30px','52px']};
        const names={small:['22px','26px'],medium:['26px','26px'],large:['clamp(28px, 3vw, 34px)','26px'],xlarge:['clamp(32px, 4vw, 44px)','32px'],xxlarge:['clamp(38px, 5vw, 56px)','38px']};
        const nameSize=names[value('name_size')]||names[size]||names.medium;
        const palette=value('palette')||'white';
        preview.classList.remove('artist-nav-left','artist-nav-right','artist-nav-center');preview.classList.add('artist-nav-'+position);
        preview.classList.toggle('is-hamburger',document.querySelector('[name=desktop_hamburger]')?.checked===true);
        ['--artist-header-height','--artist-header-padding','--artist-logo-height'].forEach((key,i)=>preview.style.setProperty(key,sizes[size][i+1]));
        preview.style.setProperty('--artist-brand-size',nameSize[0]);preview.style.setProperty('--artist-brand-phone-max',nameSize[1]);
        preview.style.setProperty('--gallery-heading',JSON.stringify(value('heading_font')||'Inter'));
        preview.style.setProperty('--gallery-body',JSON.stringify(value('body_font')||'Inter'));
        preview.style.setProperty('--artist-menu-font',JSON.stringify(value(value('menu_font')==='heading'?'heading_font':'body_font')||'Inter'));
        preview.style.setProperty('--artist-body-size',({small:14,medium:15,large:18}[value('body_size')]||15)+'px');
        preview.style.setProperty('--artist-menu-size','calc('+(palette==='charcoal'&&position==='center'&&value('menu_font')==='heading'?'20px':'var(--artist-body-size, 15px) * .867')+' + '+({default:0,larger:3,largest:6}[value('menu_size')]||0)+'px)');
        preview.style.setProperty('--gallery-background',paletteBackground(palette));
        preview.style.setProperty('--gallery-text',['charcoal','black'].includes(palette)?'#f4f2ef':'#171716');
        const link=hex(value('link_tone')||'');if(link)preview.style.setProperty('--gallery-link',link);
        const footerOn=document.querySelector('[name=show_footer]')?.checked!==false;
        document.querySelectorAll('[data-footer-state]').forEach(el=>el.textContent=footerOn?'On':'Off');
        const headingsOn=document.querySelector('[name=show_page_headings]')?.checked!==false;
        preview.querySelector('[data-page-heading-preview]')?.classList.toggle('artist-page-heading-hidden',!headingsOn);
        document.querySelectorAll('[data-page-headings-state]').forEach(el=>el.textContent=headingsOn?'On':'Off');
      }
    };
    document.querySelectorAll('[name=header]').forEach(input=>input.addEventListener('change',updateHeader));
    logoFile.addEventListener('change',()=>{
      if(localLogo){URL.revokeObjectURL(localLogo);localLogo=null;}
      const file=logoFile.files[0];logoFile.setCustomValidity('');
      if(file){
        if(file.size>2*1024*1024||!['image/png','image/jpeg','image/webp'].includes(file.type)){logoFile.setCustomValidity('Choose a PNG, JPEG or WebP logo under 2 MB.');logoFile.reportValidity();}
        else{localLogo=URL.createObjectURL(file);document.querySelector('[name=header][value=logo]').checked=true;}
      }
      updateHeader();
    });
    logoFile.form.addEventListener('change',updateHeader);logoFile.form.addEventListener('input',updateHeader);
    // Run after all preview helpers have initialized.
    queueMicrotask(updateHeader);
  }
  document.querySelectorAll('[data-font-sample]').forEach(sample=>{
    const input=document.querySelector('[name="'+sample.dataset.fontSample+'"]');
    const update=()=>{const font=JSON.stringify(input.value)+', Arial, sans-serif';sample.style.fontFamily=font;if(input.name==='body_font')document.querySelectorAll('.ms-button-options').forEach(group=>group.style.setProperty('--gallery-body',font));else document.querySelectorAll('.ms-design-preview').forEach(preview=>preview.style.fontFamily=font);};
    if(input){input.addEventListener('change',update);update();}
  });
  const hex=value=>{const match=value.trim().match(/^#?([a-f0-9]{3}|[a-f0-9]{6})$/i);if(!match)return null;const raw=match[1].toLowerCase();return '#'+(raw.length===3?raw.split('').map(c=>c+c).join(''):raw);};
  const luminance=value=>{const rgb=value.slice(1).match(/../g).map(c=>{const v=parseInt(c,16)/255;return v<=.04045?v/12.92:((v+.055)/1.055)**2.4;});return .2126*rgb[0]+.7152*rgb[1]+.0722*rgb[2];};
  const updateColours=()=>{
    const accent=hex(document.querySelector('[name=accent]')?.value||''),link=hex(document.querySelector('[name=link_tone]')?.value||'');
    const palette=document.querySelector('[name=palette]')?.value||'white',background=paletteBackground(palette);
    const paletteSample=document.querySelector('[data-palette-sample]');if(paletteSample){paletteSample.style.background=background;paletteSample.style.color=['charcoal','black'].includes(palette)?'#f4f2ef':'#171716';paletteSample.textContent=palettes[palette]?.label||'White';}
    document.querySelectorAll('.ms-button-options').forEach(group=>{group.style.setProperty('--gallery-background',background);group.style.setProperty('--gallery-text',['charcoal','black'].includes(palette)?'#f4f2ef':'#171716');if(accent){group.style.setProperty('--gallery-accent',accent);group.style.setProperty('--artist-action-ink',accent);group.style.setProperty('--artist-button-text',luminance(accent)>.179?'#000000':'#ffffff');}});
    document.querySelectorAll('.ms-design-preview').forEach(preview=>{preview.style.background=background;preview.style.color=['charcoal','black'].includes(palette)?'#f4f2ef':'#171716';});
    const sample=document.querySelector('[data-link-sample]'),hint=document.querySelector('[data-link-contrast]');
    if(link&&sample){sample.style.color=link;sample.style.background=background;const light=luminance(link),paper=luminance(background),ratio=(Math.max(light,paper)+.05)/(Math.min(light,paper)+.05);hint.textContent=ratio>=4.5?'Readable on this background · '+ratio.toFixed(1)+':1 contrast':'Low contrast on this background · try a darker or lighter color.';hint.classList.toggle('is-low',ratio<4.5);}
  };
  document.querySelectorAll('[data-colour-picker]').forEach(picker=>{
    const input=document.querySelector('[name='+picker.dataset.colourPicker+']');
    picker.addEventListener('input',()=>{input.value=picker.value;updateColours();});
    input.addEventListener('input',()=>{const colour=hex(input.value);if(colour)picker.value=colour;updateColours();});
    input.addEventListener('blur',()=>{const colour=hex(input.value);if(colour)input.value=colour;});
  });
  document.querySelector('[name=palette]')?.addEventListener('change',updateColours);
  if(document.querySelector('[data-colour-picker]'))updateColours();
  const footerPreview=document.querySelector('.ms-footer-live');
  document.querySelectorAll('[data-social-field]').forEach(input=>input.addEventListener('blur',()=>{
    const original=input.value,value=original.trim(),platform=input.dataset.socialField;
    let handle=value;
    try{
      const hosts=JSON.parse(input.dataset.socialHosts),candidate=/^https:\/\//i.test(value)?value:(hosts.some(host=>value.toLowerCase().startsWith(host+'/')||value.toLowerCase().startsWith('www.'+host+'/'))?'https://'+value:'');
      if(candidate){const url=new URL(candidate),host=url.hostname.replace(/^www\./,'');if(url.protocol==='https:'&&!url.username&&!url.password&&!url.port&&hosts.includes(host))handle=url.pathname.replace(/^\//,'').replace(/\/$/,'')+(platform==='facebook'&&url.pathname==='/profile.php'?url.search:'');}
      if(handle.startsWith('@'))handle=handle.slice(1);
      if(input.value!==handle){input.value=handle;input.dispatchEvent(new Event('input',{bubbles:true}));}
    }catch{/* Keep unrecognized input intact so server validation can explain it. */}
  }));
  if(footerPreview){
    const updateFooter=()=>{
      const palette=document.querySelector('[name=palette]').value;
      footerPreview.style.setProperty('--gallery-background',paletteBackground(palette));
      footerPreview.style.setProperty('--artist-muted',['charcoal','black'].includes(palette)?'#c1bdb6':'#6b665e');
      footerPreview.style.setProperty('--gallery-body',JSON.stringify(document.querySelector('[name=body_font]').value));
      footerPreview.style.setProperty('--artist-body-size',({small:14,medium:15,large:18}[document.querySelector('[name=body_size]').value]||15)+'px');
      const link=hex(document.querySelector('[name=link_tone]').value);if(link)footerPreview.style.setProperty('--gallery-link',link);
      // Same rules as the website: links chosen for the Contact page are not repeated in the footer, and a footer that is off is not shown.
      const onContact=document.querySelector('[name=contact_socials]')?.checked===true&&footerPreview.dataset.contactVisible==='1';
      document.querySelectorAll('[data-social-field]').forEach(input=>{document.querySelector('[data-social-preview='+input.dataset.socialField+']').hidden=onContact||!input.value.trim();});
      const footerOn=document.querySelector('[name=show_footer]')?.checked!==false;
      footerPreview.classList.toggle('is-off',!footerOn);
      document.querySelectorAll('[data-footer-off-note]').forEach(note=>{note.hidden=footerOn;});
    };
    const form=document.getElementById('microsite-design-form');form.addEventListener('input',updateFooter);form.addEventListener('change',updateFooter);updateFooter();
  }
  document.querySelectorAll('[data-size-sample]').forEach(input=>{const update=()=>{const sample=document.querySelector('[data-font-sample='+input.dataset.sizeSample+']');if(sample)sample.style.fontSize=(input.name==='heading_size'?{small:28,medium:34,large:42}:{small:14,medium:15,large:18})[input.value]+'px';};input.addEventListener('change',update);update();});
  document.querySelectorAll('[data-ms-action]').forEach(button => button.addEventListener('click', () => {
    window.dispatchEvent(new CustomEvent('microsite:action', {detail:{action:button.dataset.msAction}}));
  }));
  window.addEventListener('microsite:status', event => {
    document.querySelectorAll('[data-ms-action]').forEach(button => {button.disabled=!!event.detail.busy;});
  });
  const title=document.querySelector('[data-share-title-input]'),description=document.querySelector('[data-share-description-input]');
  title?.addEventListener('input',()=>{document.querySelectorAll('[data-share-title]').forEach(target=>{target.textContent=title.value.trim()||target.dataset.default;});});
  description?.addEventListener('input',()=>{const text=description.value.trim();document.querySelectorAll('[data-share-description]').forEach(target=>{target.textContent=text||'Add a short description of your website.';target.classList.toggle('is-empty',!text);});});
  let moving=null;

  if(designForm){
    const snapshot=()=>JSON.stringify([...new FormData(designForm)].map(([key,value])=>[key,value instanceof File?(value.name?[value.name,value.size,value.lastModified]:null):value]));
    const initial=snapshot(),pending=document.querySelector('[data-design-pending]')?.dataset.designPending==='true';
    let dirty=false;
    const update=()=>{
      dirty=snapshot()!==initial;
      document.querySelectorAll('[data-design-status]').forEach(el=>el.textContent=dirty?'Unsaved changes':pending?'Changes saved privately':'No unpublished changes');
      document.querySelectorAll('[data-design-guidance]').forEach(el=>el.textContent=dirty?'Save as draft to keep your edits privately. Publish makes these settings and saved page drafts live.':pending?'Your live website has not changed. Publish when you are ready.':'Your saved design matches the published version.');
      document.querySelectorAll('.ms-save-draft').forEach(button=>button.disabled=!dirty);
      document.querySelectorAll('.ms-publish').forEach(button=>button.disabled=!dirty&&!pending);
      document.querySelectorAll('[data-design-preview],.global-preview-button').forEach(link=>{link.setAttribute('aria-disabled',String(dirty));link.title=dirty?'Save as draft first to preview these changes.':'Open your saved draft in a new tab.';});
    };
    designForm.addEventListener('input',update);designForm.addEventListener('change',update);
    document.querySelectorAll('[data-design-preview],.global-preview-button').forEach(link=>link.addEventListener('click',event=>{if(dirty)event.preventDefault();}));
    // Help is its own focus target; clicking it must not toggle a surrounding label.
    designForm.querySelectorAll('.help-dot').forEach(dot=>dot.addEventListener('click',event=>event.preventDefault()));
    // Every On/Off switch says its state in words, and stays right when choosing a design changes it.
    designForm.querySelectorAll('input[role=switch]').forEach(input=>{
      const state=input.closest('label')?.querySelector('[data-switch-state]');
      const show=()=>{if(state)state.textContent=input.checked?'On':'Off';};
      input.addEventListener('change',show);show();
    });
    update();
  }
  const rows=[...document.querySelectorAll('.ms-row')].filter(row=>row.dataset.sitePage!=='home');
  const clearDrop=()=>rows.forEach(row=>row.classList.remove('ms-drop-before','ms-drop-after'));
  rows.forEach(row=>{
    const handle=document.createElement('span');handle.className='ms-nav-handle';handle.draggable=true;handle.title='Drag to change menu order. You can also use the arrow buttons.';handle.setAttribute('aria-hidden','true');handle.textContent='⠿';row.querySelector('.ms-page-icon').append(handle);
    handle.addEventListener('dragstart',event=>{if(matchMedia('(max-width:720px)').matches){event.preventDefault();return;}moving=row;event.dataTransfer.effectAllowed='move';event.dataTransfer.setData('text/plain',row.dataset.sitePage);});
    handle.addEventListener('dragend',()=>{moving=null;clearDrop();});
    row.addEventListener('dragover',event=>{if(!moving||moving===row)return;event.preventDefault();clearDrop();row.classList.add(event.clientY<row.getBoundingClientRect().top+row.offsetHeight/2?'ms-drop-before':'ms-drop-after');});
    row.addEventListener('drop',event=>{if(!moving||moving===row)return;event.preventDefault();const form=moving.querySelector('.ms-order form');for(const [name,value] of Object.entries({direction:row.classList.contains('ms-drop-after')?'after':'before',target_page:row.dataset.sitePage})){const input=document.createElement('input');input.type='hidden';input.name=name;input.value=value;form.append(input);}clearDrop();form.requestSubmit();moving=null;});
  });
})();
/* The same device preview is reachable from Website setup screens. */
(() => {
  let dialog,frame,opener;
  const close=()=>dialog?.close();
  function create(){
    dialog=document.createElement('dialog');dialog.className='ms-site-preview';dialog.setAttribute('aria-labelledby','ms-site-preview-title');
    dialog.innerHTML='<div class="ms-site-preview-bar"><div><strong id="ms-site-preview-title">Your website preview</strong><small>Your saved draft. Preview does not publish anything.</small></div><div class="ms-site-preview-devices"><button type="button" class="set-btn" data-preview-device="desktop" aria-pressed="true">Desktop</button><button type="button" class="set-btn" data-preview-device="phone" aria-pressed="false">Phone</button></div><button type="button" class="set-btn" data-preview-close>Back to Website</button></div><div class="ms-site-preview-stage"><iframe title="Your website preview" sandbox="allow-same-origin allow-scripts allow-popups"></iframe></div>';
    document.body.append(dialog);frame=dialog.querySelector('iframe');
    dialog.querySelector('[data-preview-close]').addEventListener('click',close);
    dialog.addEventListener('close',()=>{frame.removeAttribute('src');opener?.focus({preventScroll:true});});
    dialog.querySelectorAll('[data-preview-device]').forEach(button=>button.addEventListener('click',()=>{
      dialog.querySelector('.ms-site-preview-stage').classList.toggle('is-phone',button.dataset.previewDevice==='phone');
      dialog.querySelectorAll('[data-preview-device]').forEach(other=>other.setAttribute('aria-pressed',String(other===button)));
    }));
  }
  document.addEventListener('click',event=>{
    const link=event.target.closest('[data-ms-site-preview]');
    if(!link||event.defaultPrevented||link.getAttribute('aria-disabled')==='true'||event.ctrlKey||event.metaKey||event.shiftKey||event.altKey)return;
    if(document.getElementById('microsite-editor')){event.preventDefault();window.dispatchEvent(new CustomEvent('microsite:action',{detail:{action:'preview'}}));return;}
    const url=new URL(link.href,location.href);
    if(url.origin!==location.origin||!url.searchParams.has('site_preview'))return;
    event.preventDefault();if(!dialog)create();opener=link;
    dialog.querySelector('[data-preview-close]').textContent=document.getElementById('microsite-design-form')?'Back to Site design':'Back to Website';
    frame.src=url.href;dialog.showModal();
  });
})();

// Sharing image and Site icon: a frame shaped like the real thing. Drop or upload a photo, or pick one of the works. Every preview follows.
(() => {
  const previews = key => document.querySelectorAll(key === 'social_image' ? '[data-share-image]' : '[data-share-icon]');
  document.querySelectorAll('[data-picker]').forEach(box => {
    const key = box.dataset.picker, value = box.querySelector('[data-picker-value]'), img = box.querySelector('[data-picker-img]');
    const drop = box.querySelector('[data-picker-drop]'), empty = box.querySelector('[data-picker-empty]');
    const file = box.querySelector('[data-picker-file]'), remove = box.querySelector('[data-picker-remove]'), change = box.querySelector('[data-picker-change]');
    const works = box.querySelector('[data-picker-works]'), status = box.querySelector('[data-picker-status]'), upload = box.querySelector('[data-picker-upload]');
    const show = src => {
      for (const target of [img, ...previews(key)]) { target.hidden = !src; if (src) target.src = src; else target.removeAttribute('src'); }
      empty.hidden = !!src; change.hidden = !src; remove.hidden = !src; drop.classList.toggle('is-filled', !!src);
    };
    const say = text => { status.textContent = text; };
    const pick = () => file.click();
    upload.addEventListener('click', pick); change.addEventListener('click', pick);
    const send = async photo => {
      if (!photo) return;
      if (!['image/png', 'image/jpeg', 'image/webp'].includes(photo.type)) { say('That kind of file cannot be used. Choose a PNG, JPG or WebP picture. An .ico, SVG, GIF or iPhone HEIC file will not work.'); return; }
      if (photo.size > 2 * 1024 * 1024) { say('That picture is larger than 2 MB. Make it smaller and try again.'); return; }
      const size = await new Promise(resolve => { const probe = new Image(), url = URL.createObjectURL(photo); probe.onload = () => { URL.revokeObjectURL(url); resolve([probe.naturalWidth, probe.naturalHeight]); }; probe.onerror = () => { URL.revokeObjectURL(url); resolve(null); }; probe.src = url; });
      let advice = '';
      if (size) {
        const [w, h] = size, square = box.dataset.shape === 'square';
        if (square && Math.min(w, h) < 256) advice = ' It is quite small (' + w + ' \u00d7 ' + h + '), so it may look blurry. 512 \u00d7 512 or larger is best.';
        else if (square && Math.abs(w - h) > Math.min(w, h) * 0.05) advice = ' It is not square (' + w + ' \u00d7 ' + h + '), so it may look squashed or cut off in the tab. Crop it to a square first for the best result.';
        else if (!square && w < 600) advice = ' It is quite small (' + w + ' \u00d7 ' + h + '). A shared link looks best with a picture about 1200 pixels wide.';
        else if (!square && (w / h < 1.3 || w / h > 2.4)) advice = ' It is not a wide picture (' + w + ' \u00d7 ' + h + '), so services may trim it. Keep what matters in the middle.';
      }
      say('Uploading\u2026'); upload.disabled = change.disabled = true;
      try {
        const body = new FormData(); body.append('photo', photo); body.append('csrf', box.dataset.csrf);
        const response = await fetch(box.dataset.upload, { method: 'POST', body, credentials: 'same-origin' });
        const data = await response.json().catch(() => ({}));
        if (!response.ok || !data.ok) throw new Error(data.error || 'The photo could not be uploaded. Try a PNG, JPEG or WebP up to 2 MB.');
        value.value = 'upload:' + data.image.id; works.value = ''; show(data.image.url); say('Photo added. Press Save as draft or Publish changes to keep it.' + advice);
      } catch (error) { say(error.message); }
      upload.disabled = change.disabled = false;
    };
    file.addEventListener('change', () => { const photo = file.files[0]; file.value = ''; send(photo); });
    ['dragenter', 'dragover'].forEach(name => drop.addEventListener(name, event => { event.preventDefault(); drop.classList.add('is-over'); }));
    ['dragleave', 'drop'].forEach(name => drop.addEventListener(name, event => { event.preventDefault(); drop.classList.remove('is-over'); }));
    drop.addEventListener('drop', event => send(event.dataTransfer?.files?.[0]));
    works.addEventListener('change', () => {
      const option = works.selectedOptions[0];
      value.value = works.value; show(works.value ? option.dataset.image : ''); say(works.value ? 'Press Save as draft or Publish changes to keep it.' : '');
    });
    remove.addEventListener('click', () => { value.value = ''; works.value = ''; show(''); say('Removed. Press Save as draft or Publish changes to keep this.'); });
  });
})();
