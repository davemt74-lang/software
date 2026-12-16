// All mutations are scoped to this snapshot. Approval needs a separate
// server preview, including after any edit to the suggested choice.
export function mountPreferences({body,modal,node,button,row,hint,board,send,focus,returnToReview}){
  const root=node('section','','vp3-methods vp3-prefs'),intro=node('div','','vp3-method-intro');
  const date=seconds=>new Date(seconds*1000).toLocaleDateString(undefined,{month:'short',day:'numeric',year:'numeric'});
  const issue=(decision,fields={},render)=>void send({decision,revision:board.revision,token:board.token,...fields},render);
  const confirmAction=(label,question,decision,data={})=>button(label,()=>{
    if(window.confirm(question))issue(decision,{...data,confirmed:true});
  });
  const position=element=>{
    modal.scrollTop+=element.getBoundingClientRect().top-modal.querySelector('header').getBoundingClientRect().bottom-10;
  };
  const counts=node('div','','vp3-method-counts');
  for(const [number,name] of [[board.used,'Active'],[board.pending,board.pending===1?'Idea':'Ideas'],[board.items.filter(i=>i.status==='expired').length,'Expired']]){
    const cell=node('div');cell.append(node('strong',String(number)),node('span',name));counts.append(cell);
  }
  const manage=board.paused?
    confirmAction('Resume','Use unexpired choices again and start gathering fresh evidence from now on?','resume'):
    confirmAction('Pause','Stop using these choices and collecting new evidence until you resume? Existing report settings in Improvements still apply.','pause');
  intro.append(node('small',board.paused?'PAUSED · PRIVATE':'PRIVATE TO THIS AGENT'),counts,
    hint(board.paused?'Saved choices are inactive. Resume to collect fresh feedback.':
      'Review a suggestion or set your own preference. Only approved choices affect replies and plans.'),
    row(button('Improvements',returnToReview),button('Refresh',()=>void send()),manage));
  const policy=node('details');
  policy.append(node('summary','How learning works'),
    hint('A suggestion needs two or more matching examples and a majority of the evidence for that choice. A correction replaces a rating on the same answer.'),
    hint('Preferences expire after 90 days. Two consecutive negative ratings or unsuccessful project results on separate uses restore the previous valid choice or the default. Your specific requests, specialist settings, tests and required approvals still apply.'),
    hint('This profile keeps choices and references inside VP3. Forgetting a preference leaves your original Chat, specialist feedback and project records in place. Main Feed summaries require a separate opt-in in Improvements.'));
  intro.append(policy);root.append(intro);
  const labels={approved:'Approved',changed:'Changed',dismissed:'Dismissed',restored:'Undid',rollback:'Automatically reversed',renewed:'Renewed'};
  const history=node('details','','vp3-method-card vp3-pref-log');
  history.append(node('summary','Recent decisions ('+board.history.length+')'));
  for(const record of board.history){
    const line=node('div');
    line.append(node('strong',labels[record.event]+' · '+record.choice),hint(record.name+' · '+date(record.at)));history.append(line);
  }
  let target;
  function addItem(item){
    const field=item.field,card=node('section','','vp3-method-card'),name=v=>item.options[v]||'Default';
    card.dataset.preference=field;
    if(field===focus)target=card;
    const current=name(item.value);
    const status={active:'Active',expired:'Expired',default:'Default',paused:'Paused'}[item.status];
    const header=node('div','','vp3-pref-title');
    header.append(node('h4',item.name),node('span',status,'vp3-pref-status'));
    card.append(header);
    if(item.value){
      card.append(node('strong',current),hint((item.status==='expired'?'Expired ':'Review by ')+date(item.until)+
        (item.origin==='suggestion'?' · Approved suggestion':' · Your choice')));
      if(item.status==='active')card.append(hint(item.effect));
    }
    if(item.warning)card.append(node('p','One setback. Another on the next rated use will restore '+name(item.previous)+'.','vp3-pref-warn'));
    const last=board.history.find(e=>e.name===item.name);
    if(last?.event==='rollback')card.append(node('p',last.choice+' was reversed after two setbacks.','vp3-pref-warn'));
    if(item.suggestion){
      const suggestion=node('div','','vp3-pref-suggestion');
      suggestion.append(node('strong','Suggested · '+name(item.suggestion)),
        hint(item.leading+' of '+item.total+' examples support this choice.'));
      card.append(suggestion);
    }else if(item.muted)card.append(hint('Dismissed. New evidence can bring this suggestion back.'));
    else if(item.total&&!item.value)card.append(hint('No clear preference yet.'));
    if(item.total||item.results||last){
      const proof=node('details');
      proof.append(node('summary','Review evidence'));
      for(const entry of item.proof)proof.append(node('strong',entry.label+' · '+entry.count),hint(entry.sources.join(' / ')));
      if(item.results)proof.append(hint(item.helpful+' positive results in '+item.results+' recent rated uses.'));
      const r=item.review;
      proof.append(hint('Recent decisions · '+r.approved+' approved, '+r.changed+' changed, '+r.dismissed+' dismissed, '+r.rollback+' automatic reversals.'));
      card.append(proof);
    }
    if(!board.paused){
      const pick=node('select'),preview=node('div'),controls=node('div','','vp3-pref-pick');
      pick.setAttribute('aria-label',item.name);
      for(const [key,name] of Object.entries(item.options)){
        const option=node('option',name);option.value=key;pick.append(option);
      }
      pick.value=item.suggestion||item.value||Object.keys(item.options)[0];
      const inspect=button('Preview',()=>{
        const value=pick.value;
        issue('preview',{field,value},next=>{
          const p=next.preview;
          if(!p?.token||p.value!==value||pick.value!==value||next.revision!==board.revision)throw Error('Stale preview');
          const panel=node('section','','vp3-pref-preview');
          panel.setAttribute('aria-live','polite');
          panel.append(node('strong',item.value===value?'Renew · '+current:current+' → '+name(value)),node('p',p.effect),
            hint('Applies for 90 days. You can undo this at any time.'),
            row(button('Approve preference',()=>issue('approve',{field,value,preview:p.token,confirmed:true}),'vp3-d-primary'),
              button('Cancel',()=>{preview.replaceChildren();inspect.focus();})));
          preview.replaceChildren(panel);position(panel);
        });
      },item.suggestion?'vp3-d-primary':'');
      pick.addEventListener('change',()=>preview.replaceChildren());
      controls.append(pick,inspect);card.append(controls,preview);
    }
    const actions=[];
    if(item.suggestion)actions.push(confirmAction('Dismiss','Hide this suggestion until the evidence changes?','dismiss',{field}));
    if(item.value&&!board.paused)actions.push(confirmAction('Undo','Restore '+name(item.previous)+' for '+item.name+'?','undo',{field}));
    if(last||item.value||item.total||item.muted)actions.push(confirmAction('Forget choice','Remove this preference and its history? Future suggestions will use new evidence.','remove',{field}));
    if(actions.length)card.append(row(...actions));
    root.append(card);
  }
  const groups=[['Suggested for you',board.items.filter(i=>i.suggestion)],['Your preferences',board.items.filter(i=>!i.suggestion)]];
  for(const [title,items] of groups)if(items.length){root.append(node('h3',title));items.forEach(addItem);}
  if(board.history.length)root.append(history);
  root.append(row(confirmAction('Forget all preferences','Clear all choices and decisions, then pause personalization? Chat and project records will stay in place.','forget')));
  body.replaceChildren(root);modal.scrollTop=0;
  if(target)position(target);
}
