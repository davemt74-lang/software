(() => {
  'use strict';
  const form=document.getElementById('campaign');
  const source=form.elements.source,product=form.elements.product_id;
  function update(){
    const internal=source.value==='vp3';
    document.getElementById('catalog').hidden=!internal;
    document.getElementById('external').hidden=internal;
    product.required=internal;
    for(const name of ['product','product_url'])form.elements[name].required=!internal;
    document.getElementById('catalog-description').textContent=product.selectedOptions[0]?.dataset.description||'';
  }
  source.addEventListener('change',update);product.addEventListener('change',update);update();
})();
