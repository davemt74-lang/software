// Small orthographic solid model. All coordinates are illustrative, in scene units.
(() => {
  'use strict';
  const ns='http://www.w3.org/2000/svg';
  const make=(name,attrs={})=>{
    const node=document.createElementNS(ns,name);
    for(const [k,v] of Object.entries(attrs))node.setAttribute(k,v);
    return node;
  };
  const limit=(n,min,max)=>Math.min(max,Math.max(min,n));
  const rect=(x,y,w,h,r=3)=>{
    const l=x-w/2,t=y-h/2,b=y+h/2,e=x+w/2;
    return [[l+r,t],[e-r,t],[e,t+r],[e,b-r],[e-r,b],[l+r,b],[l,b-r],[l,t+r]];
  };
  const circle=(x,y,r,n=36)=>Array.from({length:n},(_,i)=>[x+Math.cos(i*2*Math.PI/n)*r,y+Math.sin(i*2*Math.PI/n)*r]);
  function mount(svg,onSelect){
    let angle,tilt,zoom,spread,drag,raf,state;
    function reset(){angle=-.46;tilt=.84;zoom=1;spread=false;}
    reset();
    function draw(){
      raf=null;
      if(!state)return;
      const {draft,selected,last}=state;
      const p=draft.parts,mat=draft.profile==='mat',cam=draft.profile==='camera';
      const sin=Math.sin(angle),cos=Math.cos(angle),st=Math.sin(tilt),ct=Math.cos(tilt);
      const span=mat?400:346,depth=222;
      const scale=zoom*Math.min(560/(Math.abs(cos)*span+Math.abs(sin)*depth),
        319/((Math.abs(sin)*span+Math.abs(cos)*depth)*st+(spread?156:64)*ct));
      const project=([x,y],z)=>[300+scale*(x*cos-y*sin),180+scale*((x*sin+y*cos)*st-(z-(spread?66:28))*ct)];
      const pts=(points,z)=>points.map(xy=>project(xy,z).map(k=>k.toFixed(2)).join(',')).join(' ');
      const view=document.createDocumentFragment();
      const path=(group,points,z,stroke,width=1,fill='none',closed=false)=>{
        group.append(make(closed?'polygon':'polyline',{points:pts(points,z),fill,stroke,'stroke-width':width,'stroke-linejoin':'round','stroke-linecap':'round'}));
      };
      const sheet=(g,shape,base,height,top,edge,rim)=>{
        const z=base+height;
        for(let i=0;i<shape.length;i++){
          const a=shape[i],b=shape[(i+1)%shape.length];
          const facing=(a[0]-b[0])*cos+(b[1]-a[1])*sin;
          if(facing<.001)continue;
          const face=[project(a,base),project(b,base),project(b,z),project(a,z)];
          g.append(make('polygon',{points:face.map(u=>u.join(',')).join(' '),fill:edge,stroke:edge,'stroke-width':.8}));
          if(Math.abs(facing)<Math.hypot(b[0]-a[0],b[1]-a[1])*.68)
            g.append(make('polygon',{points:face.map(u=>u.join(',')).join(' '),fill:'#031625',opacity:'.3'}));
        }
        path(g,shape,z,rim,1.3,top,true);
        return z;
      };
      const ground=make('g',{opacity:'.28','aria-hidden':'true'});
      for(let i=-340;i<=340;i+=34){
        path(ground,[[i,-340],[i,340]],-18,'#456778',.65);
        path(ground,[[-340,i],[340,i]],-18,'#456778',.65);
      }
      view.append(ground);
      const base=make('g',{'pointer-events':'none'});
      path(base,rect(4,6,span+6,depth+8,17),-12,'#061520',1,'#061520',true);
      sheet(base,rect(0,0,span,depth,14),-4,mat?12:23,mat?'#253e4e':'#537282','#122838','#718e99');
      const floor=mat?8:19;
      path(base,rect(0,0,span-12,depth-12,12),floor,'#8aa6a6',1,'#132d3e',true);
      for(const x of [-1,1])for(const y of [-1,1])path(base,circle(x*(span/2-12),y*99,2,8),floor,'#8da8ae',1,'#1a3745',true);
      view.append(base);
      const modules=[];
      const awake=last?.available&&last.held;
      const add=(key,x,y,offset,paint)=>{
        if(!p[key])return;
        const rise=spread?offset:0;
        if(spread){
          const a=project([x,y],floor),b=project([x,y],floor+rise);
          base.append(make('line',{x1:a[0],y1:a[1],x2:b[0],y2:b[1],stroke:'#8db6bd','stroke-dasharray':'4 4'}));
        }
        modules.push({key,depth:(x*sin+y*cos)*ct+rise*st,paint:()=>{
          const g=make('g',{'data-slot':key});
          const rim=last?.fault===key?'#ff716f':selected===key?'#a1ffdf':'#71939c';
          const z=floor+rise;
          paint(g,x,y,z,rim);
          view.append(g);
        }});
      };
      const pcb=(g,x,y,z,rim,w,h)=>{
        const top=sheet(g,rect(x,y,w,h),z,6,'#147868','#094139',rim);
        for(let a=-1;a<=1;a+=2)for(let i=-3;i<=3;i++){
          path(g,[[x+i*9,y+a*6],[x+i*9,y+a*(h/2-6)]],top,'#74ac89',1.3);
          path(g,rect(x+i*9,y+a*(h/2-5),4,5,0),top,'#f9db91',.6,'#e7b14d',true);
        }
        sheet(g,rect(x-9,y,29,21),top,4,'#223645','#101922','#94a7b1');
        sheet(g,rect(x+17,y,12,15,1),top,3,'#adbdc4','#718894','#d2dbd5');
      };
      const right=mat?135:110;
      add('board',right,-53,77,(g,x,y,z,rim)=>pcb(g,x,y,z,rim,p.board.model==='mini'?77:91,p.board.model==='vision'?77:66));
      add('power',right,38,38,(g,x,y,z,rim)=>{
        const w=p.power.model==='small'?68:91;
        const top=sheet(g,rect(x,y,w,70,6),z,p.power.model==='plus'?23:15,'#5075ad','#204572',rim);
        for(const side of [-1,1]){
          const a=x+side*(w/2-12);
          path(g,[[a-4,y-21],[a+4,y-21]],top,'#ecf5ff',1.6);
          if(side===1)path(g,[[a,y-25],[a,y-17]],top,'#ecf5ff',1.6);
        }
        const charge=last?.battery??100;
        path(g,rect(x,y+5,38,18,2),top,'#d7eaff',1.6,'#243954',true);
        for(let i=0;i<4&&i*25<charge;i++)path(g,rect(x-12+i*8,y+5,5,11,0),top,'none',0,charge<=15?'#ff8468':'#8deed1',true);
      });
      add('light',right,89,97,(g,x,y,z,rim)=>{
        const color=last?.fault==='light'||last?.battery===0?'#586977':awake?'#ffce71':'#45deb5';
        sheet(g,rect(x,y,p.light.model==='strip'?90:48,8,3),z,4,color,'#16857b',rim);
      });
      const speaker=(g,x,y,z,rim,r)=>{
        const a=sheet(g,circle(x,y,r),z,12,'#1c3443','#0b202d',rim);
        for(let i=1;i<=5;i++)path(g,circle(x,y,r*(.3+i*.108)),a,'#517385',1.4,'none',true);
        sheet(g,circle(x,y,r*.3),a,4,awake?'#e8b55f':'#55788c','#395264','#94b1b7');
      };
      if(mat){
        add('sensor',-58,-9,62,(g,x,y,z,rim)=>{
          const top=sheet(g,rect(x,y,251,166,12),z,9,awake?'#12695e':'#28495a','#0c2536',rim);
          path(g,rect(x,y,234,149,9),top,awake?'#7dfdd5':'#63919b',1.7,'none',true);
          for(let i=-9;i<=9;i++)path(g,[[x+i*11,y-65],[x+i*11,y+65]],top,'#42687a',3);
          if(p.sensor.model==='digital')for(let i=-5;i<=5;i++)path(g,[[x-105,y+i*11],[x+105,y+i*11]],top,'#6e979d',1.6);
          for(let i=1;i<=3;i++)path(g,circle(x,y,i*10),top,awake?'#a5ffe6':'#69bcae',2,i===1?'#3ba894':'none',true);
        });
        add('output',32,85,92,(g,x,y,z,rim)=>speaker(g,x,y,z,rim,12));
      }else{
        add(cam?'sensor':'output',-75,-23,67,(g,x,y,z,rim)=>{
          if(!cam)return speaker(g,x,y,z,rim,p.output.model==='buzzer'?28:65);
          const radius=p.sensor.model==='cam'?57:42;
          const top=sheet(g,circle(x,y,radius),z,18,'#142c45','#091f34',rim);
          for(let i=0;i<3;i++)path(g,circle(x,y,radius-7-i*8),top,i===2?'#57dfcc':'#678a9a',2,'#102339',true);
          path(g,circle(x-9,y-8,8),top,'#85bad6',1,awake?'#befff7':'#34738f',true);
        });
        add(cam?'output':'sensor',-75,70,113,(g,x,y,z,rim)=>{
          if(!cam)return pcb(g,x,y,z,rim,87,41);
          const top=sheet(g,rect(x,y,p.output.model==='oled'?80:126,51),z,8,'#123a4c','#081d32',rim);
          for(let i=0;i<3;i++)path(g,[[x-27,y+10-i*10],[x+(i%2?10:27),y+10-i*10]],top,awake?'#f1d281':'#6acabb',3);
        });
      }
      for(const [slot,x] of [['extra',mat?-139:22],['custom',mat?-51:22]]){
        add(slot,x,mat?85:slot==='custom'?44:-41,slot==='custom'?133:84,(g,a,b,z,rim)=>{
          const top=sheet(g,rect(a,b,mat?68:45,mat?25:57),z,9,slot==='custom'?'#894d85':'#ab693c','#583445',rim);
          for(const i of [-1,0,1])path(g,circle(a+i*10,b,3,10),top,'#ffdea9',1,'#efb67a',true);
        });
      }
      modules.sort((a,b)=>a.depth-b.depth).forEach(m=>m.paint());
      svg.replaceChildren(view);
    }
    const queue=()=>{if(!raf)raf=requestAnimationFrame(draw);};
    function move(cmd){
      if(cmd==='reset')reset();
      if(cmd==='left'||cmd==='right')angle+=(cmd==='left'?-1:1)*Math.PI/8;
      if(cmd==='up'||cmd==='down')tilt=limit(tilt+(cmd==='up'?.16:-.16),.19,1.54);
      if(cmd==='in'||cmd==='out')zoom=limit(zoom*(cmd==='in'?1.2:1/1.2),.65,1.8);
      if(cmd==='explode')spread=!spread;
      queue();
      return spread;
    }
    svg.addEventListener('pointerdown',e=>{
      if(!e.isPrimary||e.button!==0)return;
      drag={x:e.clientX,y:e.clientY,id:e.pointerId,angle,tilt,slot:e.target.closest('[data-slot]')?.dataset.slot};
      svg.setPointerCapture(e.pointerId);
    });
    svg.addEventListener('pointermove',e=>{
      if(!drag||e.pointerId!==drag.id)return;
      const dx=e.clientX-drag.x,dy=e.clientY-drag.y;
      if(!drag.moved&&Math.hypot(dx,dy)<4)return;
      drag.moved=true;angle=drag.angle+dx*.011;tilt=limit(drag.tilt+dy*.01,.19,1.54);queue();
    });
    svg.addEventListener('pointerup',e=>{
      if(drag&&drag.id===e.pointerId&&!drag.moved&&drag.slot)onSelect(drag.slot);
      drag=null;
    });
    svg.addEventListener('lostpointercapture',()=>{drag=null;});
    svg.addEventListener('keydown',e=>{
      const cmd={ArrowLeft:'left',ArrowRight:'right',ArrowUp:'up',ArrowDown:'down','+':'in','-':'out',Home:'reset'}[e.key];
      if(cmd){e.preventDefault();move(cmd);}
    });
    return {move,update(value){state=value;queue();},dispose(){cancelAnimationFrame(raf);state=null;}};
  }
  window.VP3HardwareLabSceneV1=Object.freeze({mount});
})();
