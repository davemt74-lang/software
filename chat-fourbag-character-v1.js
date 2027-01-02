// The match renderer is a separate, same-origin asset. A text-only card needs none of it.
(() => {
  'use strict';
  const src = new URL('assets/fourbag/player-r352.js', document.currentScript.src);
  let ready;
  function load() {
    if (!ready) ready = new Promise((resolve, reject) => {
      const script = document.createElement('script');
      script.src = src.href;
      script.onload = () => resolve(window.VP3FourbagRig);
      script.onerror = reject;
      document.head.appendChild(script);
    });
    return ready;
  }
  function paint(canvas, character) {
    if (!character?.kit || !canvas?.width || !canvas.height) return false;
    load().then(render => {
      if (!canvas.isConnected) return;
      const image = render(character);
      const w = Math.min(image.width, image.height * canvas.width / canvas.height);
      const h = w * canvas.height / canvas.width;
      canvas.getContext('2d').drawImage(image, (image.width-w)/2, (image.height-h)/2, w,h,0,0,canvas.width,canvas.height);
    }).catch(() => {
      ready = null;
      if (canvas.parentElement) canvas.replaceWith(canvas.dataset.initials || 'FB');
    });
    return true;
  }
  window.VP3FourbagCharacter = Object.freeze({paint});
})();
