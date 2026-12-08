(() => {
  'use strict';
  const rectangle = () => [[0,0],[1,0],[1,1],[0,1]];
  function canvas(w,h) {
    const c = document.createElement('canvas'); c.width=w; c.height=h; return c;
  }
  function valid(q) {
    if(q.length!==4 || q.some(p=>p.some(n=>!Number.isFinite(n)||n<0||n>1)))return false;
    return q.every(([x,y],i)=>{
      const [a,b]=q[(i+1)%4],[c,d]=q[(i+2)%4];
      return (a-x)*(d-y)-(b-y)*(c-x)>.008;
    });
  }
  // Estimate the card outline against the surrounding tabletop. Fall back to
  // the whole photograph on low contrast; all four corners remain adjustable.
  function detect(source) {
    const factor=190/Math.max(source.width,source.height);
    const c=canvas(Math.max(2,Math.round(source.width*factor)),Math.max(2,Math.round(source.height*factor)));
    const ctx=c.getContext('2d');ctx.drawImage(source,0,0,c.width,c.height);
    const {width:w,height:h,data}=ctx.getImageData(0,0,c.width,c.height);
    const border=[];
    for(let x=0;x<w;x+=3)border.push(x,(h-1)*w+x);
    for(let y=0;y<h;y+=3)border.push(y*w,y*w+w-1);
    const bg=[0,1,2].map(ch=>border.map(i=>data[4*i+ch]).sort((a,b)=>a-b)[Math.floor(border.length/2)]);
    const dist=i=>Math.max(...bg.map((v,k)=>Math.abs(v-data[4*i+k])));
    const threshold=Math.max(23,border.map(dist).sort((a,b)=>a-b)[Math.floor(border.length*.7)]+16);
    const mask=Uint8Array.from({length:w*h},(_,i)=>dist(i)>threshold?1:0);
    let largest=[];
    for(let i=0;i<mask.length;i++){
      if(!mask[i])continue;
      const component=[i];mask[i]=0;
      for(let k=0;k<component.length;k++){
        const j=component[k],x=j%w,y=Math.floor(j/w);
        for(const n of [x>0?j-1:-1,x<w-1?j+1:-1,y>0?j-w:-1,y<h-1?j+w:-1]){
          if(n>=0&&mask[n]){component.push(n);mask[n]=0;}
        }
      }
      if(component.length>largest.length)largest=component;
    }
    if(largest.length<w*h*.12)return rectangle();
    const scores=[Infinity,Infinity,Infinity,Infinity],q=rectangle();
    for(const i of largest){
      const x=(i%w)/(w-1),y=Math.floor(i/w)/(h-1);
      [x+y,y-x,-x-y,x-y].forEach((v,j)=>{if(v<scores[j]){scores[j]=v;q[j]=[x,y];}});
    }
    return valid(q)?q:rectangle();
  }
  function correct(source,q,turns=0,exposure=0) {
    if(!valid(q))throw Error('Place the four corners around the card in order.');
    const p=q.map(([x,y])=>[x*(source.width-1),y*(source.height-1)]);
    const edge=(i,j)=>Math.hypot(p[i][0]-p[j][0],p[i][1]-p[j][1]);
    const width=Math.max(edge(0,1),edge(2,3)),height=Math.max(edge(0,3),edge(1,2));
    if(Math.min(width,height)<40)throw Error('Move closer so the card fills more of the photo.');
    const scale=Math.min(1,1440/Math.max(width,height)),w=Math.round(width*scale),h=Math.round(height*scale);
    const c=canvas(w,h),ctx=c.getContext('2d'),out=ctx.createImageData(w,h);
    const src=source.getContext('2d').getImageData(0,0,source.width,source.height).data;
    const [[x0,y0],[x1,y1],[x2,y2],[x3,y3]]=p;
    const dx=x0-x1+x2-x3,dy=y0-y1+y2-y3,det=(x1-x2)*(y3-y2)-(x3-x2)*(y1-y2);
    const g=(dx*(y3-y2)-dy*(x3-x2))/det,k=((x1-x2)*dy-(y1-y2)*dx)/det;
    const gain=2**exposure;
    for(let y=0;y<h;y++)for(let x=0;x<w;x++){
      const u=x/(w-1),v=y/(h-1),z=g*u+k*v+1;
      const sx=Math.max(0,Math.min(source.width-1,((x1-x0+g*x1)*u+(x3-x0+k*x3)*v+x0)/z));
      const sy=Math.max(0,Math.min(source.height-1,((y1-y0+g*y1)*u+(y3-y0+k*y3)*v+y0)/z));
      const ix=Math.floor(sx),iy=Math.floor(sy),fx=sx-ix,fy=sy-iy;
      const a=(iy*source.width+ix)*4,b=ix+1<source.width?a+4:a,d=iy+1<source.height?a+source.width*4:a,e=d+b-a;
      const o=(y*w+x)*4;
      for(let ch=0;ch<3;ch++)out.data[o+ch]=gain*((1-fy)*((1-fx)*src[a+ch]+fx*src[b+ch])+fy*((1-fx)*src[d+ch]+fx*src[e+ch]));
      out.data[o+3]=255;
    }
    ctx.putImageData(out,0,0);if(!turns)return c;
    const rotated=canvas(turns%2?h:w,turns%2?w:h),r=rotated.getContext('2d');
    r.translate(rotated.width/2,rotated.height/2);r.rotate(turns*Math.PI/2);r.drawImage(c,-w/2,-h/2);return rotated;
  }
  window.VP3CardImage={detect,correct,valid,rectangle,canvas};
})();
