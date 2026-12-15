// Local interactive tools. Inputs stay in the current dialog until the owner
// explicitly prepares a Chat draft or saves a prompt. No tools or network calls.
const field=(label,example,type='text',limits={})=>({label,example,type,...limits});
const lines=(label,example)=>field(label,example,'textarea');
const number=(label,example,min=1,max=100000,step=1)=>field(label,example,'number',{min,max,step});
const money=(label,example)=>number(label,example,0,10000000,.01);
const choice=(label,options)=>field(label,options[0],'select',{options});
const clock=(label,example)=>field(label,example,'time');
const list=value=>value.split('\n').map(s=>s.trim()).filter(Boolean);
const total=numbers=>numbers.reduce((a,b)=>a+b,0);
const dollars=amount=>amount.toLocaleString('en-US',{style:'currency',currency:'USD'});
const pct=n=>Number(n.toFixed(1))+'%';
const pad=v=>String(v).padStart(2,'0');
const stamp=t=>Math.floor(t/60)+':'+pad(t%60);
const minutes=time=>Number(time.slice(0,2))*60+Number(time.slice(3));
function time(value){
  const days=Math.floor(value/1440), n=value-days*1440;
  return pad(Math.floor(n/60))+':'+pad(n%60)+(days?' ('+(days>0?'+':'')+days+'d)':'');
}
function check(ok,msg){if(!ok)throw new RangeError(msg);}
function rows(value,min=1,max=12){
  const out=list(value);
  check(out.length>=min&&out.length<=max,'Use '+min+' to '+max+' nonempty lines.');
  return out;
}
function sized(value){
  return rows(value).map(line=>{
    const found=line.match(/^(.+?)\s+(\d{1,4})$/);
    check(found&&Number(found[2])>0,'End each line with a positive whole number. Example: Review 15');
    return [found[1],Number(found[2])];
  });
}
function web(value){
  let u;
  try{u=new URL(value);}catch{}
  check(u&&['http:','https:'].includes(u.protocol)&&!u.username&&!u.password,'Use a complete http or https address without login details.');
  return u;
}
const result=(headline,lines,request,visual=null)=>({headline,lines,request,visual});
const tool=(title,description,fields,run,seed=null)=>({title,description,fields,run,seed});
const append=(text,item)=>[text,item.title].filter(Boolean).join('\n');
const replace=(_,item)=>item.title;
export const workbenches={
  production:tool('Shot timer','Divide a running time between shots. Give important shots a higher weight.',[
    lines('Shot and weight, one per line','Establishing shot 1\nProduct in use 3\nClosing detail 2'),number('Total seconds',60,1,86400)
  ],([shots,duration])=>{
    const parsed=sized(shots),weight=total(parsed.map(r=>r[1]));
    check(duration>=parsed.length,'Allow at least one second per shot.');
    let at=0,sum=0;
    const plan=parsed.map(([name,w],i)=>{
      sum+=w;
      const end=i+1+Math.round((duration-parsed.length)*sum/weight);
      const label=stamp(at)+' – '+stamp(end)+'  '+name;at=end;return label;
    });
    return result(parsed.length+' shots · '+stamp(duration),plan,'Make a capture checklist for this timed shot list.');
  },(text,item)=>append(text,{title:item.title+' 1'})),
  tasks:tool('Plan a work block','Fit tasks in the order you enter them. Each line ends with the minutes needed.',[
    lines('Task and minutes','Return call 10\nReview orders 20\nUpdate catalog 45'),number('Available minutes',45,1,1440)
  ],([value,budget])=>{
    let left=budget,done=0;
    const plan=sized(value).map(([name,n])=>{
      if(n>left)return 'Later · '+name+' ('+n+' min)';
      left-=n;done++;return 'This block · '+name+' ('+n+' min)';
    });
    return result(done+' fit · '+left+' min free',plan,'Help me prioritize this work block and plan the deferred tasks.');
  },(text,item)=>append(text,{title:item.title+' 15'})),
  planning:tool('Find focus time','Subtract busy periods from a local workday. Overlapping events count only once.',[
    clock('Start','09:00'),clock('End','17:00'),lines('Busy periods, HH:MM–HH:MM','09:30-10:15\n12:00-13:00\n14:00-15:00'),number('Minimum minutes',60,1,1440)
  ],([start,end,busy,min])=>{
    let cursor=minutes(start);const stop=minutes(end);
    check(cursor<stop,'Choose a start before the end of the same day.');
    const periods=rows(busy).map(line=>{
      const m=line.match(/^((?:[01]\d|2[0-3]):[0-5]\d)\s*[-–]\s*((?:[01]\d|2[0-3]):[0-5]\d)$/);
      check(m&&minutes(m[1])<minutes(m[2]),'Use one same-day interval per line, such as 09:30-10:15.');
      return [minutes(m[1]),minutes(m[2])];
    }).sort((a,b)=>a[0]-b[0]);
    const gaps=[];
    for(const [a,b] of [...periods,[stop,stop]]){
      const until=Math.min(stop,a);
      if(until-cursor>=min)gaps.push(time(cursor)+' – '+time(until)+' · '+(until-cursor)+' min');
      cursor=Math.max(cursor,b);
      if(cursor>=stop)break;
    }
    return result(gaps.length+' available blocks',gaps.length?gaps:['No gap of '+min+' min between '+start+' and '+end+'.'],'Check these possible focus blocks against my calendar before suggesting a time.');
  }),
  research:tool('Compare sources','Group links by host and spot duplicates before reviewing the evidence. No pages are fetched.',[
    field('Research question','Which local cooling methods save the most energy?'),lines('Source URLs','https://example.org/field-study\nhttps://example.com/data\nhttps://example.org/field-study#summary')
  ],([topic,links])=>{
    const all=rows(links,2).map(v=>{const u=web(v);u.hash='';return u.href;});
    const unique=[...new Set(all)],hosts=new Set(unique.map(v=>web(v).hostname.replace(/^www\./,'')));
    return result(hosts.size+' hosts · '+(all.length-unique.length)+' duplicate links',[topic,...unique],'Compare the evidence for this question, flag shared sources and explain any conflicting claims.');
  }),
  brainstorm:tool('Rank ideas','Score impact and effort from 1 to 5. The highest impact per unit of effort comes first.',[
    lines('Idea, impact, effort','Quick reorder, 5, 2\nWeekly digest, 4, 1\nNew checkout, 5, 5')
  ],([text])=>{
    const ideas=rows(text).map(line=>{
      const m=line.match(/^(.+),\s*([1-5]),\s*([1-5])$/);
      check(m,'Use an idea followed by two scores, such as Weekly digest, 4, 1.');
      return {title:m[1],ratio:m[2]/m[3],score:m[2]+'/'+m[3]};
    }).sort((a,b)=>b.ratio-a.ratio);
    return result('First to test · '+ideas[0].title,ideas.map(x=>x.title+' · '+x.score+' = '+x.ratio.toFixed(2)),'Suggest a low-cost experiment to validate my highest-ranked idea.');
  },(text,item)=>append(text,{title:item.title+', 3, 3'})),
  profile:tool('Preview your introduction','See how your opening reads in a short public profile. This preview stays private.',[
    field('Display name','Mesa Kitchen'),lines('Introduction','We make hand-stretched pizza in Phoenix. Ask us about today’s specials.'),number('Preview length',80,20,300)
  ],([name,text,n])=>{
    const chars=Array.from(text.replace(/\s+/g,' '));
    return result(name,[chars.length>n?chars.slice(0,n-1).join('')+'…':chars.join(''),chars.length+' characters · '+Math.max(chars.length-n,0)+' over the preview limit'],'Refine my profile introduction for this length. Keep it private.\n'+text);
  }),
  media:tool('Sequence a playlist','Add songs from listening history or type your own. Reorder the lines to change the queue.',[
    lines('Track titles','Desert Drive\nEvening Light\nDesert Drive'),choice('Order',['As entered','Reverse','Alphabetical'])
  ],([text,order])=>{
    const unique=new Map();
    for(const song of rows(text,1,20))if(!unique.has(song.toLowerCase()))unique.set(song.toLowerCase(),song);
    const songs=[...unique.values()];
    if(order==='Reverse')songs.reverse();
    if(order==='Alphabetical')songs.sort((a,b)=>a.localeCompare(b));
    return result(songs.length+' tracks · '+(list(text).length-songs.length)+' repeats removed',songs.map((x,i)=>(i+1)+'. '+x),'Prepare a private playlist in this order. Check for ambiguous matches and wait for me to press Play.');
  },append),
  gmail:tool('Plan a follow-up','Choose a thread and count weekdays from a date. Weekends are skipped. Holidays are not included.',[
    field('Email subject','Updated delivery estimate'),field('Starting date','2026-12-14','date'),number('Weekdays to wait',2,1,90)
  ],([subject,date,delay])=>{
    const d=new Date(date+'T12:00:00Z');
    check(Number.isFinite(d.getTime())&&d.getUTCFullYear()<9999,'Use a valid starting date.');
    let remaining=delay;
    while(remaining>0){d.setUTCDate(d.getUTCDate()+1);if(d.getUTCDay()%6!==0)remaining--;}
    return result('Follow up '+d.toLocaleDateString(undefined,{weekday:'short',month:'short',day:'numeric',timeZone:'UTC'}),[subject,'Due '+d.toISOString().slice(0,10)+' · '+delay+' weekdays after '+date],'Draft a brief follow-up for this email. Check whether it has a reply first. Leave it unsent.');
  },replace),
  github:tool('Triage checks','Paste one check per line, ending in its result. Failures and pending checks appear first.',[
    lines('Check and result','Cloud tests failed\nPackage queued\nLint passed\nDocs skipped')
  ],([text])=>{
    const buckets=[[],[],[],[]];
    for(const line of rows(text,1,30)){
      const m=line.match(/^(.+?)\s+(fail(?:ed|ure)?|error|cancelled|canceled|timed_out|pending|running|in_progress|queued|pass(?:ed)?|success|skipped|neutral)$/i);
      check(m,'End each check with failed, pending, queued, running, passed or skipped.');
      const i=/fail|error|cancel|timed/i.test(m[2])?0:/pend|running|progress|queued/i.test(m[2])?1:/pass|success/i.test(m[2])?2:3;
      buckets[i].push(m[1]+' · '+m[2]);
    }
    return result('Needs review · '+buckets[0].length+' · '+buckets[1].length+' pending · '+buckets[2].length+' passed',buckets.flat(),'Review these check results and suggest the narrowest useful rerun. Verify required checks before recommending a merge.');
  }),
  coding:tool('Inspect JSON','Validate a JSON sample locally. Inspect its structure without executing any code.',[
    lines('JSON sample','{"items":[{"id":1,"ready":true}],"page":1}')
  ],([text])=>{
    let value;
    try{value=JSON.parse(text);}catch(e){throw new RangeError('Invalid JSON. '+e.message.slice(0,120));}
    const type=x=>Array.isArray(x)?'array ('+x.length+')':x===null?'null':typeof x;
    const keys=value&&typeof value==='object'?Object.keys(value):[];
    const shape=keys.slice(0,12).map(k=>k+' · '+type(value[k]));
    return result('Valid JSON · '+type(value),[keys.length+' top-level entries · '+new TextEncoder().encode(text).length+' bytes',...shape],'Design validation and regression tests for this JSON structure. Ask for missing constraints.');
  }),
  'app-suggestions':tool('Estimate time saved','Compare repeated manual work with the effort of building a small app.',[
    field('Workflow','Prepare order summaries'),number('Runs each week',5),number('Minutes saved per run',12),number('Build hours',4,0.25,10000,.25)
  ],([task,runs,saved,hours])=>{
    const minutes=runs*saved;
    return result((minutes/60).toFixed(1)+' hours saved each week',[task,'Build time recovered after '+Math.ceil(hours*60/minutes)+' weeks at '+runs+' uses per week.','Excludes maintenance.'],'Scope a small app for this workflow, including a way to measure the actual time saved.');
  },replace),
  transcripts:tool('Extract commitments','Paste meeting notes to separate explicit actions, decisions and unanswered questions. Review before sharing.',[
    lines('Meeting notes','Decision: Use the shorter cut.\nDave will send the mix.\nWho approves the artwork?')
  ],([text])=>{
    const found=[[],[],[],[]];
    for(const line of rows(text,1,35)){
      const i=/\?$/.test(line)?2:/\b(decided|decision|agreed|approved)\b/i.test(line)?1:/\b(action|todo|will|follow[- ]up|due|needs? to)\b/i.test(line)?0:3;
      found[i].push(line);
    }
    return result(['Action','Decision','Question'].map((label,i)=>found[i].length+' '+label.toLowerCase()+(found[i].length===1?'':'s')).join(' · '),found.flatMap((lines,i)=>lines.map(x=>['Action','Decision','Question','Review'][i]+' · '+x)),'Verify these draft meeting notes. List owners and due dates only when explicit.');
  },(text,item)=>append(text,{title:item.detail||item.title})),
  video:tool('Build a cut list','Enter the length of each clip in seconds to preview the timeline with overlaps.',[
    lines('Clip and seconds','Opening 8\nInterview 32\nClosing shot 5'),number('Crossfade seconds',1,0,60)
  ],([text,fade])=>{
    let at=0;const clips=sized(text);
    const parts=clips.map(([label,duration],i)=>{
      const overlap=(i>0?fade:0)+(i<clips.length-1?fade:0);
      check(duration>overlap,'Shorten the crossfade so each clip has time between transitions.');
      const start=at-(i?fade:0);at=start+duration;
      return stamp(start)+' – '+stamp(at)+'  '+label;
    });
    return result('Running time · '+stamp(at),parts,'Draft an edit plan using these cut points and '+fade+'-second crossfades.');
  },(text,item)=>append(text,{title:item.title+' 5'})),
  'image-generator':tool('Frame a composition','Preview the aspect ratio and calculate the dimensions of a safe area for your subject.',[
    field('Subject','A telescope on a desert ridge'),choice('Frame',['Square 1:1','Story 9:16','Portrait 4:5','Landscape 16:9']),number('Inset on each edge (%)',10,0,45)
  ],([subject,format,pad])=>{
    const [x,y]=format.split(' ')[1].split(':').map(Number),w=x>y?1920:1080,h=Math.round(w*y/x),factor=1-pad/50;
    return result(w+' × '+h+' px',[subject,format+' · Keep the subject inside the central '+Math.floor(w*factor)+' × '+Math.floor(h*factor)+' px.'],'Design a composition around this subject and framing. Describe the lighting and focal point.',{w,h,x:pad,y:pad,width:100-2*pad,height:100-2*pad});
  }),
  annotation:tool('Index a passage','Find a phrase in your passage and collect matching lines with line numbers.',[
    lines('Passage','The first draft is ready.\nA reviewer is needed.\nRevise the draft on Friday.'),field('Find phrase','draft')
  ],([text,term])=>{
    const parts=text.split('\n'),hits=[];
    parts.forEach((v,i)=>{if(v.toLowerCase().includes(term.toLowerCase()))hits.push('L'+(i+1)+' · '+v);});
    return result(hits.length+' matching lines for “'+term+'”',hits.length?hits.slice(0,15):['No matches in this passage.'],'Explain how this phrase is used in the matching lines. Preserve the references.');
  },(_,item)=>item.detail||item.title),
  canvas:tool('Preview a responsive grid','Calculate the columns that fit at common screen widths and inspect a sample layout.',[
    number('Minimum card width (px)',180,60,1500),number('Gap (px)',12,0,100),number('Outer padding (px)',16,0,100)
  ],([width,gap,pad])=>{
    const sizes=[320,390,768,1280];
    const data=sizes.map(px=>{
      const inner=px-2*pad,n=Math.max(1,Math.floor((inner+gap)/(width+gap)));
      return {n,px,w:Math.floor((inner-gap*(n-1))/n)};
    });
    return result('Layout at four widths',data.map(r=>r.px+' px · '+r.n+' × '+r.w+' px'+(r.w<width?' · shrink to fit':'')),'Use this grid in a responsive Canvas draft. Test keyboard navigation and horizontal overflow.',{grid:data});
  }),
  mission:tool('Check milestone pace','Estimate whether the current pace meets your deadline.',[
    field('Milestone','Review 12 recordings'),number('Total units',12),number('Completed',5,0),number('Days elapsed',4),number('Days left',3)
  ],([name,count,done,elapsed,left])=>{
    check(done<=count,'Completed units cannot exceed the total.');
    const need=count-done;
    return result(pct(100*done/count)+' complete · '+(need===0?'done':done*left>=need*elapsed?'on pace':'behind pace'),[name,need+' remaining · '+(need/left).toFixed(2)+' per day needed','Current pace · '+(done/elapsed).toFixed(2)+' per day'],'Suggest a plan for this milestone using the remaining days.',{progress:done/count});
  },replace),
  'connected-sites':tool('Compare page addresses','Check a proposed page move for changes in host, path and query keys. No site is contacted.',[
    field('Current page','https://example.com/menu?source=home'),field('New page','https://shop.example.com/menu')
  ],([from,to])=>{
    const a=web(from),b=web(to),lost=[...new Set([...a.searchParams.keys()].filter(k=>!b.searchParams.has(k)))];
    return result(a.origin===b.origin?'Same origin':'Origin changes',[a.origin+a.pathname+' → '+b.origin+b.pathname,'Removed parameters · '+(lost.join(', ')||'none'),a.hash===b.hash?'Anchor unchanged':'Anchor changed',a.protocol==='https:'&&b.protocol==='http:'?'Review the change to HTTP.':'Destination protocol · '+b.protocol.slice(0,-1)],'Prepare a redirect and link verification checklist for this move.');
  }),
  advertising:tool('Pace a campaign','Model the remaining daily spend and estimated clicks. This does not change your campaign.',[
    money('Budget ($)',300),money('Spent ($)',120),number('Days left',6,1,1000),number('Cost per click ($)',1.5,.01,10000,.01)
  ],([budget,spent,days,cpc])=>{
    const cents=Math.round((budget-spent)*100),available=Math.max(0,cents);
    return result(cents<0?dollars(-cents/100)+' over budget':dollars(Math.floor(available/days)/100)+' per day',[dollars(available/100)+' available across '+days+' days',Math.floor(available/Math.round(cpc*100))+' estimated clicks at '+dollars(cpc)+' per click'],'Review this ad budget and suggest adjustments for my approval.');
  }),
  marketing:tool('Build a campaign link','Add UTM tags while keeping unrelated query parameters and the page anchor.',[
    field('Landing page','https://example.org/menu#specials'),field('Source','newsletter'),field('Medium','email'),field('Campaign','winter lunch')
  ],([page,source,medium,campaign])=>{
    const u=web(page);for(const [key,v] of Object.entries({source,medium,campaign}))u.searchParams.set('utm_'+key,v);
    return result('Tagged campaign link',[u.href],'Draft two campaign messages for this tagged destination.');
  }),
  hardware:tool('Design a device','Describe a device, cost limit and selling price. Preview the board in 3D, then save to price your parts and manufacturing run.',[
    field('What should it do?','Design a smart welcome mat for under $75 and sell for $149'),
    choice('Functions',['Match my description','Voice and audio','Display only','Camera only','Screen and camera']),
    choice('SDK service',['Self install','Assisted setup','Custom SDK']),
    number('Cost limit per unit ($, 0 if open)',0,0,100000,.01),
    number('Selling price ($, 0 if open)',0,0,100000,.01)
  ],([goal,features,service,budget,retail=0])=>{
    check(goal.trim().length>=3&&goal.length<=300,'Describe the device in 3 to 300 characters.');
    const amount=pattern=>Number((goal.match(pattern)?.[1]||'0').replace(/,/g,''));
    budget=budget||amount(/\b(?:under|below|at most|no more than|budget(?: of)?|cost(?: limit)?(?: of)?|manufacture for|build for)\s*\$?\s*(\d[\d,]*(?:\.\d{1,2})?)/i);
    retail=retail||amount(/\b(?:sell(?: it)? for|retail(?: price)?(?: of| at| for)?|selling price(?: of)?)\s*\$?\s*(\d[\d,]*(?:\.\d{1,2})?)/i);
    check([budget,retail].every(n=>Number.isFinite(n)&&n>=0&&n<=100000),'Enter prices between $0 and $100,000.');
    // A proposal never selects a sensor permission or issues a command.
    const auto=features==='Match my description';
    const need=pattern=>pattern.test(goal.replace(/\b(?:no|without|exclude|omit|avoid)\s+(?:a |the )?(camera|screen|display|video|lcd|vision|motion|speaker|audio)\b/gi,''));
    const camera=auto?need(/\b(camera|photos?|images?|video|vision|see|watching|scan|visual|capture)\b/i):/camera/i.test(features);
    const lcd=auto?need(/\b(screen|display|lcd|touchscreen|readout|monitor|show)\b/i):/display|screen/i.test(features);
    const voice=need(/\b(audio|speaker|sound|voice|assistant|microphone|music|talk|hear|listen|mic|speech|intercom)\b/i);
    const components=[];
    const add=(name,notes,sdk=true)=>components.push({name,category:sdk?'sensor':'other',notes,sdk_change_required:sdk});
    const mat=need(/\b(mat|doormat|pressure pad)\b/i);
    if(mat)add('Pressure sensor pad','Confirm the activation range, input interface and repeatability with the chosen board.');
    if(need(/\b(motion|presence|occupancy)\b/i))add('Presence sensor','Verify sensing area, interface and driver support.');
    if(need(/\b(temperature|humidity|thermometer)\b/i))add('Environmental sensor','Check measurement range, interface and calibration.');
    if(mat)add('Mat insert and protected electronics housing','Check load rating, clearance and moisture protection. Keep the board outside the footfall area.',false);
    else if(need(/\b(outdoor|weatherproof|waterproof|kitchen|wearable)\b/i))add('Protective enclosure','Review mounting, exposure and component clearances.',false);
    check(!auto||lcd||camera||voice||components.some(p=>p.sdk_change_required),'Choose the required functions to select a kit. Other designs need a custom review.');
    const screen=camera||lcd,custom=screen&&(!camera||!lcd);
    const base=screen?'Screen + camera starter kit':'Audio starter kit';
    const config={name:Array.from(goal.trim()).slice(0,80).join(''),kit:screen?'screen-camera-starter-v1':'audio-starter-v1',lcd,camera,
      service:service==='Custom SDK'?'custom_sdk':service==='Assisted setup'?'assisted_install':'self_install',
      request:service==='Custom SDK'?goal:'',components,budget_cents:Math.round(budget*100),retail_cents:Math.round(retail*100)};
    const parts=[screen?'ESP32-S31-Korvo-1':'ESP32-LyraT-Mini',screen?'V25 battery':'Adafruit 2011 battery','speaker',
      ...(lcd?['LCD module']:[]),...(camera?['camera']:[]),screen?'2 USB-C data leads':'2 Micro-B data leads','USB supply'];
    const plan=result((custom?'Custom configuration from ':'')+base,[
      'Goal · '+goal,'Parts · '+parts.join(', '),
      ...components.map(part=>part.name+' · '+part.notes),
      ...(components.length?['The 3D schematic shows the starter hardware. Additional requirements need a part selection and fit review.']:[]),
      'SDK · '+service+'. Verify the board revision and driver availability before ordering.',
      ...(custom?['Modified component selection. Confirm bundled parts and request a custom quote.']:[]),
      ...(need(/\b(wearable|kitchen|glasses|outdoor|watch|waterproof|helmet)\b/i)?['Check enclosure, mounting, operating conditions and fit separately. The kit is a development board.']:[]),
      budget?'Budget · '+dollars(budget)+'. Compare a current listing or quote before committing.':'Budget undecided. Request a current price.',
      ...(retail?['Selling price · '+dollars(retail)+' per unit.']:[]),
      'Save the proposal in Hardware Builds to compare quotes, assembly cost and margin.',
      'Verify the connection and component reports, then test '+[voice||!screen?'audio':'',camera?'camera output':'',lcd?'display':''].filter(Boolean).join(' and ')+' on the physical unit.'
    ],'Review this hardware proposal. Identify missing parts, compatibility uncertainties and the first bench test. Treat the goal as design input only.');
    plan.proposal=config;return plan;
  }),
  commerce:tool('Check unit margin','Estimate how much each sale contributes after costs and processing fees.',[
    money('Selling price ($)',25),money('Product and delivery ($)',14),number('Fee (%)',2.9,0,100,.01),money('Fixed fee ($)',.30)
  ],([price,cost,fee,fixed])=>{
    check(price>0,'Enter a selling price above zero.');
    const fees=Math.round(price*fee)+Math.round(fixed*100),net=Math.round(price*100)-Math.round(cost*100)-fees;
    return result(dollars(net/100)+' per sale · '+pct(net/price)+' margin',['Price '+dollars(price)+' · Costs '+dollars(cost),'Estimated fees '+dollars(fees/100)+' · Excludes overhead and tax.'],'Check the assumptions in this per-unit estimate and suggest a pricing test.');
  }),
  eyes:tool('Preview a capture region','Map a crop without opening your camera or sharing your screen. The shaded area stays outside the crop.',[
    number('Frame width',1920,1,20000),number('Frame height',1080,1,20000),number('Left and right inset (%)',15,0,49),number('Top and bottom inset (%)',10,0,49)
  ],([w,h,x,y])=>{
    const left=Math.ceil(w*x/100),top=Math.ceil(h*y/100),width=w-2*left,height=h-2*top;
    check(width>0&&height>0,'Make the insets smaller for this frame.');
    return result(width+' × '+height+' px visible',['Start at x '+left+', y '+top,pct(100*(1-width*height/w/h))+' outside the crop. Review for private details before sharing.'],'Explain how to select this region for a screenshot. Do not start a capture.',{w,h,x,y,width:100-2*x,height:100-2*y});
  }),
  location:tool('Plan a departure','Work backward from an arrival time. Travel time is your estimate. GPS stays untouched.',[
    field('Destination label','Rehearsal'),clock('Arrive by','18:00'),number('Travel minutes',35,1,1440),number('Extra minutes',10,0,300)
  ],([name,arrive,travel,extra])=>result('Leave by '+time(minutes(arrive)-travel-extra),[name+' · arrive by '+arrive,travel+' minutes of travel + '+extra+' minutes of buffer'],'Prepare an arrival reminder for this plan. Ask for the date and destination before scheduling.')),
  development:tool('Build a test matrix','Cross workflow steps with user contexts to find missing acceptance cases.',[
    lines('Workflow steps','Save draft\nReopen\nUndo'),lines('User contexts','Owner on desktop\nOwner on phone\nAccess revoked')
  ],([actions,contexts])=>{
    const steps=[...new Set(rows(actions,1,6))],modes=[...new Set(rows(contexts,1,5))];
    return result(steps.length*modes.length+' acceptance cases',modes.flatMap(mode=>steps.map(step=>mode+' · '+step)),'Turn this test matrix into acceptance criteria, including denial and recovery expectations.');
  },append)
};

function diagram(node,visual){
  if(visual.grid){
    const block=node('div','','vp3-grid-demo');
    for(const r of visual.grid){
      const strip=node('div');strip.style.gridTemplateColumns='repeat('+r.n+',1fr)';
      for(let i=0;i<r.n;i++)strip.append(node('span'));
      block.append(node('small',r.px+' px'),strip);
    }
    return block;
  }
  if('progress' in visual){
    const bar=node('progress');bar.max=1;bar.value=visual.progress;bar.setAttribute('aria-label','Milestone completion');return bar;
  }
  const frame=node('div','','vp3-frame-demo'),safe=node('div');
  frame.style.aspectRatio=visual.w+'/'+visual.h;
  frame.style.width='min(100%, '+Math.min(320,170*visual.w/visual.h)+'px)';
  for(const [property,key] of [['left','x'],['top','y'],['width','width'],['height','height']])safe.style[property]=visual[key]+'%';
  frame.append(safe);return frame;
}

export function mountDashboard({id,top,sources,tool,send,live,stage,node,hint,button,row,reveal,save,openList,learn,hardware,partners}){
  const spec=workbenches[id],inputs=[],form=node('div','','vp3-bench-fields');
  const output=node('div','','vp3-bench-result');
  output.setAttribute('role','status');
  const title=node('h3',spec.title);
  title.tabIndex=-1;
  const toolJump=button(spec.title,()=>{tool.scrollIntoView({block:'start'});title.focus({preventScroll:true});});
  toolJump.setAttribute('aria-label','Jump to '+spec.title);
  top.insertBefore(toolJump,top.lastChild);
  if(id==='hardware'){
    top.firstChild.textContent='Hardware Builds';
    top.append(button('Open My hardware',()=>hardware('unit')),button('VP3 Store',()=>hardware('store')));
    const library=node('details','','vp3-hardware-parts');
    library.append(node('summary','Component library'));
    const catalog=window.VP3_HARDWARE_BUILDS_V1?.catalog;
    if(catalog){
      for(const part of [...Object.values(catalog.boards),...Object.values(catalog.batteries),catalog.speaker]){
        const card=node('div','','vp3-source-card');
        card.append(node('strong',part.name),hint([part.usb,part.connector,part.kind,part.dims?part.dims.join(' × ')+' mm':'',part.note].filter(Boolean).join(' · ')));
        if(part.ports?.length)card.append(hint(part.ports.map(p=>[p.role,p.connector].filter(Boolean).map(value=>value.replaceAll('_',' ')).join(' · ')).join(' / ')));
        if(part.display||part.camera)card.append(hint('Display and camera profile available.'));
        library.append(card);
      }
    }else library.append(hint('Enable Hardware Builds to inspect the kit catalog.'));
    tool.after(library);
  }
  tool.dataset.tool=id;tool.replaceChildren(title,hint(spec.description),form);
  for(const f of spec.fields){
    const label=node('label',f.label);
    const el=node(f.type==='textarea'?'textarea':f.options?'select':'input');
    if(f.options){
      for(const value of f.options)el.append(new Option(value,value));
    }else if(f.type==='textarea'){
      el.rows=3;el.maxLength=3000;
    }else{
      el.type=f.type;
      if(f.type==='number'){el.step=f.step;el.min=f.min;el.max=f.max;}
      if(f.type==='text')el.maxLength=300;
    }
    el.placeholder=f.example;el.autocomplete='off';el.required=!(id==='hardware'&&f.type==='number');
    el.addEventListener('input',()=>output.replaceChildren());
    label.append(el);form.append(label);inputs.push(el);
  }
  function run(){
    output.replaceChildren();
    for(const el of inputs){
      if(!el.value.trim()||!el.checkValidity()){
        output.append(hint(el.validationMessage||'Enter a value for '+el.parentNode.firstChild.textContent+'.'));
        el.focus();return;
      }
    }
    try{
      const values=inputs.map(el=>el.type==='number'?(el.value===''&&!el.required?0:el.valueAsNumber):el.value.trim());
      const r=spec.run(values);
      const text=[r.request,'',r.headline,...r.lines].join('\n');
      const content=node('div','','vp3-bench-copy');
      content.append(node('strong',r.headline));
      if(r.visual)content.append(diagram(node,r.visual));
      for(const line of r.lines)content.append(node('div',line));
      const actions=row(),notice=hint('');
      if(id==='hardware'&&r.proposal){
        actions.append(button('Preview in 3D',()=>hardware('proposal',r.proposal),'vp3-d-primary'));
        const intake={research:['Research parts','Check manufacturer documentation for revision, fit and compatibility. Compare dated prices and alternatives with source links.'],
          coding:['Plan SDK work','Prepare a driver, SDK and bench test plan. Identify missing device support. Do not flash hardware.'],
          commerce:['Review sourcing','Review listing readiness, packed stock, missing components and the need for a quote. Do not place an order.']};
        for(const [key,[label,prompt]] of Object.entries(intake))if(partners?.[key])
          actions.append(button(label,()=>partners[key]([prompt,r.headline,...r.lines].join('\n'))));
        notice.textContent='Preview opens a private draft. Specialist questions wait for you to send them.';
      }
      if(text.length<=8000)actions.append(button('Draft in Chat',()=>stage(text,notice)));
      if(save&&Array.from(text).length<=1200)actions.append(button('Save as prompt',()=>save(spec.title,text)));
      if(actions.childElementCount<2&&save)notice.textContent='Shorten the result to 1,200 characters to save it as a prompt.';
      if(learn&&text.length<=5000)actions.append(button('Try with feedback',()=>learn(text)));
      output.append(content,actions,notice);
    }catch(e){output.append(hint(e instanceof RangeError?e.message:'Check the values and try again.'));}
    reveal(output);
  }
  const example=button('Try example',()=>{
    if(inputs.some((el,i)=>el.type!=='select-one'&&el.value&&el.value!==String(spec.fields[i].example))
        &&!window.confirm('Replace your current inputs with sample values?'))return;
    inputs.forEach((el,i)=>{el.value=spec.fields[i].example;});run();
  });
  const clear=button('Clear',()=>{
    for(const input of inputs)if(input.options)input.selectedIndex=0;else input.value='';
    output.replaceChildren();inputs[0].focus();
  });
  tool.append(row(button('Preview result',run,'vp3-d-primary'),example,clear),output);
  const format=value=>new Date(value).toLocaleString(undefined,{month:'short',day:'numeric',hour:'numeric',minute:'2-digit',timeZoneName:'short'});
  const header=node('div','','vp3-source-head'),content=node('div'),refresh=button('Refresh',load);
  header.append(node('h3','Recent activity'),refresh);
  const info=hint('');info.setAttribute('role','status');
  sources.replaceChildren(header,info,content);
  let currentGroup='',loading=false;
  async function load(){
    if(!live()||loading)return;
    loading=refresh.disabled=true;info.textContent='Checking saved activity…';
    try{
      const {source}=await send('source');
      if(!live())return;
      if(!source?.groups?.length)throw Error('empty');
      info.textContent='Updated '+format(source.as_of);
      const groups=source.groups;
      const nav=node('div','','vp3-source-tabs'),items=node('div','','vp3-source-items');
      content.replaceChildren(nav,items);
      function draw(group){
        currentGroup=group.label;items.replaceChildren();
        for(const btn of nav.children)btn.setAttribute('aria-pressed',String(btn.textContent===group.label));
        if(group.metrics){
          const metrics=node('div','','vp3-source-stats');
          for(const [label,value] of Object.entries(group.metrics)){
            const stat=node('div');stat.append(node('strong',String(value)),node('small',label));metrics.append(stat);
          }
          items.append(metrics);if(group.at)items.append(hint('Batch reviewed '+format(group.at)));
        }
        if(!group.items.length){
          const empty={unconfigured:'Set up this source in the workspace to see updates here.',
            disabled:'This source is off.',forbidden:'This view requires additional access.',
            unavailable:'This source is unavailable. Retry or open the workspace.'};
          items.append(hint(empty[group.coverage]||'No recent items to show.'));
        }
        const show=(item)=>{
          const card=node('div','','vp3-source-card'),header=node('div'),actions=node('div','','vp3-source-actions');
          header.append(node('strong',item.title));
          if(item.tag)header.append(node('small',item.tag));
          card.append(header);
          if(item.detail)card.append(hint(item.detail));
          if(item.at)card.append(node('time',format(item.at)));
          if(item.track&&id==='media'){
            const play=button('Play',async()=>{
              if(!live())return;
              play.disabled=true;
              try{
                if(!await window.STONEFELLOW_CHAT_CONTINUITY?.playActivityTrack?.(item.track))throw Error('unavailable');
                if(live())info.textContent='Playing '+item.title+'. Use the Chat player for playback controls.';
              }catch{if(live())info.textContent='Playback is unavailable here. Open the track or refresh your listening history.';}
              finally{play.disabled=false;}
            });
            actions.append(play);
          }
          if(item.list&&id==='tasks')actions.append(button('View list',()=>openList(item.list)));
          if(id==='hardware'&&item.href){
            const target=new URL(item.href,location.href);
            const q=target.searchParams;
            if(target.origin===location.origin&&target.pathname.endsWith('/chat.php')){
              if(q.has('hardware_build_id'))actions.append(button('Open build',()=>hardware('build',q.get('hardware_build_id'))));
              if(q.has('hardware_unit_id'))actions.append(button('Check unit',()=>hardware('unit',q.get('hardware_unit_id'))));
              if(q.has('hardware_order_id'))actions.append(button('View order',()=>hardware('store',{orderId:q.get('hardware_order_id')})));
            }
          }
          if(item.href&&!actions.childElementCount){
            let target;
            try{target=new URL(item.href,location.href);}catch{}
            if(target&&target.origin===location.origin&&!target.username&&!target.password&&/^https?:$/.test(target.protocol)){
              const a=node('a',id==='gmail'&&group.label==='Scan health'?'Latest inbox post ↗':'Open ↗');
              a.href=target.href;a.target='_blank';a.rel='noopener noreferrer';actions.append(a);
            }
          }
          if(spec.seed&&!(id==='gmail'&&!['Latest arrivals','Needs attention'].includes(group.label))&&!(id==='media'&&group.label==='My playlists')){
            const pick=button(({media:'Add to sequence',tasks:'Add to block',gmail:'Plan follow-up',
              production:'Add shot',video:'Add clip',mission:'Check pace',annotation:'Index excerpt',
              brainstorm:'Rank idea',transcripts:'Add to notes','app-suggestions':'Estimate time',development:'Add step'})[id]||'Use in tool',()=>{
              const value=spec.seed(inputs[0].value.trim(),item);
              if(value.length>inputs[0].maxLength){info.textContent='The first field is full. Shorten it before adding another item.';return;}
              inputs[0].value=value;output.replaceChildren();reveal(tool);inputs[0].focus();
            });
            actions.append(pick);
          }
          if(actions.childElementCount)card.append(actions);
          items.append(card);
        };
        const paint=values=>{
          items.querySelectorAll('.vp3-source-card,.vp3-source-more').forEach(n=>n.remove());
          values.slice(0,3).forEach(show);
          if(values.length>3){
            const more=button('Show '+(values.length-3)+' more',()=>{more.remove();values.slice(3).forEach(show);},'vp3-source-more');
            items.append(more);
          }
        };
        if(group.items.length>2){
          const filter=node('input');filter.type='search';filter.placeholder='Filter '+group.label.toLowerCase();
          filter.setAttribute('aria-label',filter.placeholder);filter.autocomplete='off';
          filter.addEventListener('input',()=>{
            const term=filter.value.toLocaleLowerCase().trim();
            const matches=group.items.filter(r=>[r.title,r.detail,r.tag].join(' ').toLocaleLowerCase().includes(term));
            paint(matches);
            if(!matches.length)items.append(node('p','No matches in this preview.','vp3-source-card'));
          });
          items.append(filter);
        }
        paint(group.items);
      }
      if(groups.length>1)for(const g of groups)nav.append(button(g.label,()=>draw(g)));
      const selected=groups.find(g=>g.label===currentGroup)||groups.find(g=>g.items.length)||groups[0];
      const headings={tasks:'Tasks and reminders',planning:'Your schedule',media:'Music and video',gmail:'Inbox review',
        hardware:'Your devices and builds',commerce:'Orders and fulfillment',coding:'Build queue',production:'Production desk'};
      header.firstChild.textContent=groups.length===1?selected.label:headings[id]||'Recent activity';
      draw(selected);
    }catch(e){
      if(!live())return;
      content.replaceChildren();
      info.textContent=e.status===409?'Access changed. Reopen this specialist.':'Could not read current records. Refresh or open the workspace.';
    }finally{loading=refresh.disabled=false;}
  }
  void load();
}
