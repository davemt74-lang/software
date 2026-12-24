'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const listeners = new Map(), boxes = [], reads = [];
const window = {
  addEventListener: (type, fn) => listeners.set(type, fn), dispatchEvent() {},
  VP3TaskWorkspaceV1: {request: () => new Promise(resolve => reads.push(resolve))}
};
class Element {
  constructor(tag) { this.tag = tag; this.dataset = {}; this.children = []; }
  addEventListener() {}
  setAttribute() {}
  append(...nodes) { this.children.push(...nodes); }
  prepend(...nodes) { this.children.unshift(...nodes); }
  add(option) { this.append(option); }
  remove() { this.removed = true; }
  querySelector() { return null; }
  querySelectorAll() { return this.children.filter(child => child.tag !== 'span'); }
}
const document = {
  createElement: tag => new Element(tag),
  querySelectorAll: selector => selector.includes('[data-reminder-id]') ? boxes : []
};
vm.runInNewContext(fs.readFileSync(require.resolve('../task-chat-actions-v1.js'),'utf8'),
  {window,document,Event:class {},Option:class {}});
const send = detail => listeners.get('vp3:task-record-changed')({detail});
const show = (id, occurrence_id) => {
  const element = new Element('div');
  window.VP3TaskChatActionsV1.bind(element,{reminder:{id,occurrence_id}},{current:()=>true,messageId:occurrence_id});
  const box = element.children[0];
  boxes.push(box);
  return box;
};
const complete = () => reads.shift()({mode:'reminder',record:{reminder:{recurrence:'daily'}}});
const active = box => !box.removed && box.querySelectorAll().some(control=>!control.removed);

(async()=>{
  const card = show(81,92), old = show(81,91), other = show(82,93), late = show(81,92);
  complete();complete();complete();
  await new Promise(setImmediate);
  assert.ok(active(card)&&active(old)&&active(other));
  send({kind:'reminder',choice:'still_active',id:81,occurrence_id:92});
  assert.ok(active(card));
  send({kind:'reminder',choice:'done_today',id:81,occurrence_id:92});
  complete();
  await new Promise(setImmediate);
  assert.ok(!active(card)&&!active(late)&&active(old)&&active(other));
  send({kind:'reminder',choice:'stop_repeating',id:81});
  assert.ok(!active(old)&&active(other));
  send({kind:'task',choice:'complete_task',id:1,closed_reminder_id:82});
  assert.ok(!active(other));
  console.log('PASS saved buttons, late response, same-title series, task and recurrence boundaries');
})().catch(error=>{console.error(error);process.exitCode=1;});
