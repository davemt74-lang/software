(() => {
  'use strict';
  const form=document.getElementById('campaign');
  const source=form.elements.source,product=form.elements.product_id;
  function update(){
    const internal=source.value==='vp3';
    document.getElementById('catalog').hidden=!internal;
    document.getElementById('external').hidden=internal;
    const network=form.elements.affiliate_mode.value==='vp3';
    document.getElementById('vp3-program').hidden=!network;
    document.getElementById('outside-program').hidden=network;
    document.getElementById('affiliate-store').hidden=!network||internal;
    form.elements.affiliate_url.required=!network;
    form.elements.store.required=network&&!internal;
    form.elements.store_item.required=network&&!internal;
    product.required=internal;
    for(const name of ['product','product_url'])form.elements[name].required=!internal;
    document.getElementById('catalog-description').textContent=product.selectedOptions[0]?.dataset.description||'';
  }
  form.elements.affiliate_mode.addEventListener('change',update);
  source.addEventListener('change',update);product.addEventListener('change',update);update();
})();
