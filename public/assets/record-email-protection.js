(() => {
  const decodeCloudflareEmail = (encoded) => {
    if (!encoded || encoded.length < 4 || encoded.length % 2 !== 0) return '';
    const key = parseInt(encoded.slice(0, 2), 16);
    if (Number.isNaN(key)) return '';

    let value = '';
    for (let index = 2; index < encoded.length; index += 2) {
      const byte = parseInt(encoded.slice(index, index + 2), 16);
      if (Number.isNaN(byte)) return '';
      value += String.fromCharCode(byte ^ key);
    }

    try {
      return decodeURIComponent(escape(value));
    } catch (_) {
      return value;
    }
  };

  const restoreEmails = (root = document) => {
    root.querySelectorAll('[data-cfemail]').forEach((node) => {
      const email = decodeCloudflareEmail(node.getAttribute('data-cfemail') || '');
      if (!email) return;

      if (node.matches('a.__cf_email__')) {
        node.replaceWith(document.createTextNode(email));
        return;
      }

      node.textContent = email;
      node.removeAttribute('data-cfemail');
    });
  };

  restoreEmails(document);

  document.addEventListener('studio:record-tab-loaded', () => {
    const panel = document.querySelector('.record-tab-content');
    if (panel) restoreEmails(panel);
  });
})();
