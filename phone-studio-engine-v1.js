(() => {
  'use strict';
  // Coordinates are fractions of the artboard. Undo stores recipes, never pixel copies.
  const fonts={Sans:'Arial, sans-serif',Serif:'Georgia, serif',Mono:'monospace',Round:'"Trebuchet MS", sans-serif'};
  const shapes=['Box','Oval','Star','Heart','Diamond','Spark','Arch','Frame','Disc','Sun'];
  const looks=['Original','Mono','Amber','Cool','Fade'];
  const limit=4096, pixels=16*1024*1024, layers=32, photos=6, MiB=1048576;
  const clamp=(v,lo,hi)=>Math.max(lo,Math.min(hi,v));
  const uuid=()=>crypto.randomUUID();
  const fail=message=>{throw Error(message);};
  const scale=(w,h,size)=>Math.min(1,size/Math.max(w,h));
  const canvas=(w,h)=>{
    const c=document.createElement('canvas');
    c.width=Math.max(1,Math.round(w));c.height=Math.max(1,Math.round(h));
    return c;
  };
  const release=c=>{c.width=c.height=1;};
  const context=c=>c.getContext('2d')||fail('Memory is low. Try a smaller size.');
  function encode(c,type='image/png',quality=.93) {
    return new Promise((resolve,reject)=>c.toBlob(b=>b&&b.type===type?resolve(b):reject(Error('Could not encode this size. Try a smaller copy.')),type,quality));
  }
  function layer(kind,x,y,w,h,color='#ffffff',props={}){
    return {kind,x,y,w,h,color,angle:0,opacity:100,visible:true,...props};
  }
  const shape=(type,x=.5,y=.5,w=.36,h=.36,color='#ffbc58')=>layer('shape',x,y,w,h,color,{shape:type});
  const text=(value,x=.5,y=.5,h=.12,color='#ffffff',font='Sans')=>layer('text',x,y,.9,h,color,{text:value,font,bold:true});
  const photo=(x=.5,y=.5,w=1,h=1)=>layer('photo',x,y,w,h,'#d8e5e1',{asset:'',zoom:100,panX:50,panY:50,turn:0,brightness:100,contrast:100,saturation:100,look:'Original'});
  function design(name,width=1080,height=1080,bg='#f9f6ee',items=[]){
    return {version:1,name,width,height,bg,items};
  }
  // Real editable layers are also used for every template thumbnail.
  const templates={
    Album:()=>design('Night drive',1600,1600,'#191941',[
      shape('Box',.49,.5,.86,.86,'#f37251'),shape('Disc',.60,.48,.83,.83,'#232139'),
      shape('Oval',.60,.48,.28,.28,'#ffd479'),shape('Oval',.60,.48,.037,.037,'#191941'),
      text('SIDE   /   A',.5,.128,.04,'#fff6db','Mono'),text('NIGHT',.5,.65,.183,'#fff6db'),
      text('DRIVE',.5,.81,.183,'#fff6db'),shape('Spark',.23,.31,.20,.2,'#fff6db')]),
    Greeting:()=>design('A little joy',1200,1500,'#ffedde',[
      shape('Arch',.5,.5,.87,.91,'#ad3550'),shape('Sun',.5,.34,.44,.352,'#ffb88b'),
      shape('Heart',.5,.34,.28,.215,'#fff3d9'),shape('Spark',.22,.5,.13,.106,'#ffdf87'),
      shape('Spark',.78,.5,.13,.106,'#ffdf87'),text('A little joy',.5,.655,.123,'#fff3d9','Serif'),
      text('JUST FOR YOU',.5,.788,.036,'#ffdf87','Mono')]),
    Product:()=>design('New collection',1200,1500,'#193c38',[
      shape('Box',.5,.397,.91,.712,'#e6eabc'),shape('Arch',.5,.422,.61,.66,'#b1c58b'),
      photo(.5,.427,.56,.51),text('New collection',.5,.835,.082,'#faf4de','Serif'),
      text('AVAILABLE NOW',.5,.929,.03,'#e6eabc','Mono')]),
    Collage:()=>design('Two of us',1500,1200,'#f8e6c7',[
      {...photo(.255,.434,.45,.8),color:'#d27d69'},{...photo(.745,.434,.45,.8),color:'#3d777d'},
      text('Together',.5,.916,.098,'#273635','Serif')]),
    Wallpaper:()=>design('First light',1080,2160,'#28264a',[
      shape('Oval',.54,.52,.66,.33,'#ffa37b'),shape('Spark',.2,.23,.12,.06,'#ffe2b3'),
      shape('Spark',.81,.32,.065,.032,'#ffe2b3'),shape('Oval',.18,.78,1.34,.48,'#c26471'),
      shape('Oval',.86,.88,1.6,.62,'#643e70'),shape('Oval',.1,.97,1.33,.51,'#28264a')]),
    Blank:()=>design('Untitled')
  };
  // Decode with the browser's EXIF orientation. Rasterize once so originals and
  // location tags never enter saved work, even inside a portable project.
  async function normalize(file,remaining=pixels,fromStore=false){
    if(!file?.size||file.size>40*MiB)fail('Choose a photo up to 40 MB.');
    const type=file.type.toLowerCase();
    if(!/^image\/(jpeg|png|webp|avif|heic|heif)$/.test(type))fail('Choose a supported still photo.');
    const ext=type.slice(6);
    const info=await window.VP3LocalFilesV1.inspect(new File([file],'photo.'+ext,{type}));
    if(info.error)fail('This file is not a supported photo.');
    const url=URL.createObjectURL(file),img=new Image();
    let out;
    try{
      img.src=url;
      await img.decode().catch(()=>fail('This browser could not read the photo. Try PNG or JPEG.'));
      const w=img.naturalWidth,h=img.naturalHeight;
      if(!w||!h||w*h>50e6)fail('That photo is too large to edit here.');
      const s=scale(w,h,limit);
      if(Math.round(w*s)*Math.round(h*s)>remaining)fail('This design is at its image memory limit. Use a smaller photo.');
      out=canvas(w*s,h*s);
      context(out).drawImage(img,0,0,out.width,out.height);
      // Saved bytes were already normalized. Avoid repeated JPEG loss across revisions.
      const blob=fromStore&&s===1?file:await encode(out,type==='image/jpeg'?'image/jpeg':'image/png',.97);
      if(blob.size>40*MiB)fail('This photo needs a smaller working copy.');
      const ps=scale(out.width,out.height,1024),preview=canvas(out.width*ps,out.height*ps);
      context(preview).drawImage(out,0,0,preview.width,preview.height);
      return {blob,preview,width:out.width,height:out.height,scaled:s<1};
    }finally{URL.revokeObjectURL(url);img.removeAttribute('src');if(out)release(out);}
  }
  // A common pixel path makes adjustments work on WebKit versions without context.filter.
  function tone(c,p){
    if(p.look==='Original'&&p.brightness===100&&p.contrast===100&&p.saturation===100)return;
    const ctx=context(c),bright=p.brightness/100,contrast=p.contrast/100,sat=p.look==='Mono'?0:p.saturation/100;
    const [rr,gg,bb]=({Amber:[21,5,-19],Cool:[-15,4,22],Fade:[19,12,20]})[p.look]||[0,0,0];
    const k=bright*contrast*(p.look==='Fade' ? .8 : 1),bias=128*(1-contrast);
    for(let y=0;y<c.height;y+=96){
      const strip=ctx.getImageData(0,y,c.width,Math.min(96,c.height-y)),d=strip.data;
      for(let i=0;i<d.length;i+=4){
        const l=(.299*d[i]+.587*d[i+1]+.114*d[i+2])*(1-sat);
        d[i]=(l+sat*d[i])*k+bias+rr;d[i+1]=(l+sat*d[i+1])*k+bias+gg;d[i+2]=(l+sat*d[i+2])*k+bias+bb;
      }
      ctx.putImageData(strip,0,y);
    }
  }
  function crop(img,p,w,h){
    const c=canvas(w,h),ctx=context(c);
    const odd=p.turn%180!==0,iw=odd?img.height:img.width,ih=odd?img.width:img.height;
    const s=Math.max(c.width/iw,c.height/ih)*p.zoom/100;
    ctx.translate((c.width-iw*s)*p.panX/100+iw*s/2,(c.height-ih*s)*p.panY/100+ih*s/2);
    ctx.rotate(p.turn*Math.PI/180);ctx.drawImage(img,-img.width*s/2,-img.height*s/2,img.width*s,img.height*s);
    tone(c,p);
    return c;
  }
  function graphic(ctx,p,w,h){
    ctx.fillStyle=ctx.strokeStyle=p.color;ctx.lineWidth=Math.max(1,Math.min(w,h)*.032);
    ctx.beginPath();
    switch(p.shape){
      case 'Box':ctx.fillRect(-w/2,-h/2,w,h);break;
      case 'Frame':{
        const lw=ctx.lineWidth;ctx.strokeRect((-w+lw)/2,(-h+lw)/2,w-lw,h-lw);break;
      }
      case 'Oval':case 'Disc':
        ctx.ellipse(0,0,w/2,h/2,0,0,2*Math.PI);ctx.fill();
        if(p.shape==='Disc'){
          ctx.strokeStyle='rgba(255,255,255,.18)';ctx.lineWidth=w*.003;
          for(let r=.22;r<.49;r+=.03){ctx.beginPath();ctx.ellipse(0,0,w*r,h*r,0,0,2*Math.PI);ctx.stroke();}
        }
        break;
      case 'Arch':
        ctx.ellipse(0,0,w/2,h/2,0,Math.PI,2*Math.PI);ctx.lineTo(w/2,h/2);ctx.lineTo(-w/2,h/2);ctx.fill();break;
      case 'Heart':
        ctx.moveTo(0,.47*h);ctx.bezierCurveTo(-1.05*w,-.21*h,-.19*w,-.79*h,0,-.29*h);
        ctx.bezierCurveTo(.19*w,-.79*h,1.05*w,-.21*h,0,.47*h);ctx.fill();break;
      default:{
        const n=({Star:5,Spark:4,Sun:18,Diamond:4})[p.shape],inner=({Star:.46,Spark:.23,Sun:.78,Diamond:Math.SQRT1_2})[p.shape];
        for(let i=0;i<2*n;i++){const a=i*Math.PI/n,r=i%2?inner:1;ctx.lineTo(w*r*Math.sin(a)/2,-h*r*Math.cos(a)/2);}
        ctx.fill();
      }
    }
  }
  function drawItem(ctx,p,img){
    if(!p.visible)return;
    const cw=ctx.canvas.width,ch=ctx.canvas.height,w=cw*p.w,h=ch*p.h;
    ctx.save();ctx.translate(p.x*cw,p.y*ch);ctx.rotate(p.angle*Math.PI/180);ctx.globalAlpha=p.opacity/100;
    ctx.fillStyle=p.color;
    if(p.kind==='text'){
      ctx.font=(p.bold?'bold ':'')+h+'px '+fonts[p.font];ctx.textAlign='center';ctx.textBaseline='middle';
      ctx.fillText(p.text,0,0,w);
    }else if(p.kind==='shape')graphic(ctx,p,w,h);
    else if(img){
      const frame=crop(img,p,w,h);
      ctx.drawImage(frame,-w/2,-h/2,w,h);release(frame);
    }else{
      ctx.fillRect(-w/2,-h/2,w,h);
      ctx.fillStyle='#13282d';ctx.font='bold '+Math.min(w/7,h/5)+'px Arial';ctx.textAlign='center';ctx.textBaseline='middle';
      ctx.fillText('+ Photo',0,0,w*.85);
    }
    ctx.restore();
  }
  function start(c,doc,size){
    const s=scale(doc.width,doc.height,size);
    c.width=Math.max(1,Math.round(doc.width*s));c.height=Math.max(1,Math.round(doc.height*s));
    const ctx=context(c);ctx.fillStyle=doc.bg;ctx.fillRect(0,0,c.width,c.height);
    return ctx;
  }
  function paint(c,doc,assets,size=900){
    const ctx=start(c,doc,size);
    for(const p of doc.items)drawItem(ctx,p,assets.get(p.asset)?.preview);
    return c;
  }
  async function flatten(doc,assets,type,check,maximum=limit){
    const c=canvas(1,1);
    try{
      const ctx=start(c,doc,maximum);
      for(const p of doc.items){
        check();if(!p.visible)continue;
        if(p.kind!=='photo'){drawItem(ctx,p);continue;}
        if(!p.asset)fail('Fill each photo slot or hide it before exporting.');
        const img=new Image(),url=URL.createObjectURL(assets.get(p.asset).blob);
        try{img.src=url;await img.decode();check();drawItem(ctx,p,img);}
        finally{img.removeAttribute('src');URL.revokeObjectURL(url);}
        await new Promise(resolve=>setTimeout(resolve,0));
      }
      check();
      const blob=await encode(c,type==='pdf'?'image/jpeg':type);
      check();return type==='pdf'?pdf(blob,c.width,c.height):blob;
    }finally{release(c);}
  }
  // Single-page image PDF. Offsets count bytes including the binary JPEG stream.
  function pdf(jpeg,w,h){
    const chunks=[],offset=[0];let size=0;
    const append=value=>{const part=typeof value==='string'?new TextEncoder().encode(value):value;chunks.push(part);size+=part.size??part.length;};
    const object=value=>{offset.push(size);append((offset.length-1)+' 0 obj\n'+value+'\nendobj\n');};
    const k=Math.min(.75,792/Math.max(w,h)),width=(w*k).toFixed(3),height=(h*k).toFixed(3);
    append('%PDF-1.4\n');
    object('<< /Type /Catalog /Pages 2 0 R >>');
    object('<< /Type /Pages /Kids [3 0 R] /Count 1 >>');
    object('<< /Type /Page /Parent 2 0 R /MediaBox [0 0 '+width+' '+height+'] /Resources << /XObject << /Photo 4 0 R >> >> /Contents 5 0 R >>');
    offset.push(size);
    append('4 0 obj\n<< /Type /XObject /Subtype /Image /Width '+w+' /Height '+h+' /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /DCTDecode /Length '+jpeg.size+' >>\nstream\n');
    append(jpeg);append('\nendstream\nendobj\n');
    const commands='q '+width+' 0 0 '+height+' 0 0 cm /Photo Do Q\n';
    object('<< /Length '+commands.length+' >>\nstream\n'+commands+'endstream');
    const xref=size;
    append('xref\n0 6\n0000000000 65535 f \n');
    for(const n of offset.slice(1))append(String(n).padStart(10,'0')+' 00000 n \n');
    append('trailer\n<< /Size 6 /Root 1 0 R >>\nstartxref\n'+xref+'\n%%EOF\n');
    return new Blob(chunks,{type:'application/pdf'});
  }
  window.VP3StudioEngine=Object.freeze({canvas,context,encode,release,paint,flatten,normalize,shapes,fonts,looks,photo,shape,text,design,templates,
    limit,layers,pixels,photos,MiB,fail,uuid,clamp});
})();
