(() => {
  'use strict';
  const canvas=(w,h)=>Object.assign(document.createElement('canvas'),{width:w,height:h});
  async function image(url){
    const i=new Image();i.src=url;await i.decode();return i;
  }
  function sample(img){
    const c=canvas(14,14),ctx=c.getContext('2d',{willReadFrequently:true});ctx.drawImage(img,0,0,14,14);
    const data=ctx.getImageData(0,0,14,14).data;
    const luminance=(i)=>(data[i]*.299+data[i+1]*.587+data[i+2]*.114);
    const bg=[0,13,182,195].reduce((s,n)=>s+luminance(n*4),0)/4;
    const bytes=[];const colors=[0,0,0];let count=0;
    for(let i=0;i<data.length;i+=4){
      const l=luminance(i);bytes.push(Math.round(bg>180?Math.max(0,bg-l):Math.abs(l-bg)));
      if(Math.abs(l-bg)>28){for(let k=0;k<3;k++)colors[k]+=data[i+k];count++;}
    }
    const [r,g,b]=colors.map(v=>v/Math.max(1,count));
    const max=Math.max(r,g,b),min=Math.min(r,g,b);
    const color=max-min<30?(max<72?'black':max>195?'white':'gray'):max===b?(r>g*1.25?'purple':'blue'):max===g?(r>g*.90?'yellow':'green'):(g>b*1.45?(g>r*.78?'yellow':r<145?'brown':'orange'):b>r*.65?'pink':'red');
    return {pixels:btoa(String.fromCharCode(...bytes)),color};
  }
  async function fit(portrait,product,x,y,size){
    const [person,article]=await Promise.all([image(portrait),image(product)]);
    const scale=Math.min(1,960/Math.max(person.naturalWidth,person.naturalHeight));
    const c=canvas(Math.max(1,Math.round(person.naturalWidth*scale)),Math.max(1,Math.round(person.naturalHeight*scale)));
    const ctx=c.getContext('2d');ctx.drawImage(person,0,0,c.width,c.height);
    const garment=window.VP3MarketingCreativeRender.productCutout(article,true,32);
    const width=c.width*size,height=width*garment.height/garment.width;
    ctx.drawImage(garment,c.width*x-width/2,c.height*y,width,height);
    return {canvas:c,observation:sample(article)};
  }
  async function personalize(fitting,art){
    const brand=await image(art),c=canvas(768,960),ctx=c.getContext('2d');
    const frame=(source,box)=>{
      const w=source.naturalWidth||source.width,h=source.naturalHeight||source.height;
      const ratio=Math.min(box.w/w,box.h/h);
      ctx.drawImage(source,box.x+(box.w-w*ratio)/2,box.y+(box.h-h*ratio)/2,w*ratio,h*ratio);
    };
    ctx.drawImage(brand,0,0,c.width,c.height);
    ctx.fillStyle='rgba(0,0,0,.18)';ctx.fillRect(0,0,c.width,c.height);
    frame(fitting,{x:58,y:58,w:c.width-116,h:c.height-116});
    return new Promise((ok,no)=>c.toBlob(v=>v?ok(v):no(Error('Could not render this preview.')),'image/jpeg',.88));
  }
  window.VP3PrivateCampaignTest=Object.freeze({fit,personalize});
})();
