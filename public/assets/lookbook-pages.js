(() => {
  const shell = document.querySelector('.lookbook-shell');
  if (!shell) return;
  const fitPages = () => {
    const style = getComputedStyle(shell);
    const available = shell.clientWidth - parseFloat(style.paddingLeft) - parseFloat(style.paddingRight);
    const width = parseFloat(style.getPropertyValue('--lb-w'));
    if (available > 0 && width > 0) shell.style.setProperty('--lb-scale', Math.min(1, available / width));
  };
  fitPages();
  new ResizeObserver(fitPages).observe(shell);
})();
