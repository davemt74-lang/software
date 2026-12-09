(() => {
  'use strict';
  window.VP3MeetingNotes = function(host, {contact, scan=0, focus=0, history=false, request, showCard}) {
    const el = (tag, text) => {
      const node = document.createElement(tag);
      if (text) node.textContent = text;
      return node;
    };
    const wrap = el('section');
    wrap.className = 'meeting-notes';
    host.replaceChildren(wrap);
    const button = (label, click) => {
      const node = el('button', label);
      node.type = 'button';
      node.onclick = click;
      return node;
    };
    if (history) wrap.append(el('h3','Meeting notes'));
    const form = el('form'), label = el('label','Meeting note'), input = el('textarea');
    input.required = true;
    input.maxLength = 1000;
    input.rows = 3;
    label.append(input);
    const submit = el('button','Save meeting note');
    submit.type = 'submit';
    const status = el('p');
    status.setAttribute('role','status');
    const entries = el('div');
    const add = button('Add meeting note', () => { form.hidden=false; add.hidden=true; input.focus(); });
    form.hidden = true;
    form.append(label, el('small','Type a note or use your keyboard’s dictation microphone.'), submit);
    const cancel = button('Cancel note', () => { form.hidden=true; add.hidden=false; add.focus(); });
    form.append(cancel);
    let lastText, requestID, generation=0;
    function row(item) {
      const article = el('article'), date = new Date(Number(item.created_epoch)*1000);
      const time = el('time',date.toLocaleString());
      time.dateTime = date.toISOString();
      article.append(time, el('p',item.note));
      if (item.scan_id && showCard) article.append(button('View card from this meeting',()=>showCard(Number(item.scan_id))));
      return article;
    }
    const more = button('Earlier meeting notes',()=>load(cursor));
    let cursor=0;
    more.hidden = true;
    async function load(before=0) {
      const ticket=++generation;
      more.disabled=true;
      try {
        const data=await request('meeting_note_list',{contact_id:contact,before});
        if(ticket!==generation)return;
        if(!before)entries.replaceChildren();
        for(const item of data.notes)if(Number(item.id)!==focus)entries.append(row(item));
        cursor=data.before;more.hidden=!cursor;
      } catch(e) { if(ticket===generation)status.textContent=e.message; }
      finally { if(ticket===generation)more.disabled=false; }
    }
    form.onsubmit = async event => {
      event.preventDefault();
      if(submit.disabled)return;
      const note=input.value.trim();
      if(!note){input.focus();return;}
      if(lastText!==note){requestID=crypto.randomUUID();lastText=note;}
      input.disabled=submit.disabled=cancel.disabled=true;
      try {
        await request('meeting_note_save',{contact_id:contact,scan_id:scan,note,request_id:requestID});
        lastText=null;input.value='';form.hidden=true;add.hidden=false;
        status.textContent='Meeting note saved.';add.focus();
        if(history)await load();
      } catch(e) { status.textContent=e.message; }
      finally { input.disabled=submit.disabled=cancel.disabled=false; }
    };
    wrap.append(add,form,status);
    if(history){
      if(focus){
        const match=el('section');
        wrap.append(match);
        request('meeting_note_list',{contact_id:contact,note_id:focus}).then(data=>{
          const item=data.notes[0];
          if(!item){match.textContent='This meeting note is unavailable.';return;}
          match.append(el('h4','Matched meeting note'),row(item));
          if(item.scan_id && wrap.isConnected)showCard(Number(item.scan_id));
        }).catch(e=>{match.textContent=e.message;});
      }
      wrap.append(entries,more);
      void load();
    }
  };
})();
