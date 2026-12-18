import test from 'node:test';
import assert from 'node:assert/strict';
import {view,allowed} from './view.mjs';
const state = {text:'@everyone '.repeat(600),battle:'x'.repeat(2000),name:'Player',title:'Forest',actions:[]};
test('private guild and user',()=>{
  const i={guildId:'123',user:{id:'42'}};
  assert.ok(allowed(i,{guild:'123',user:'42'}));
  assert.ok(!allowed(i,{guild:'456',user:'42'}));
  assert.ok(!allowed(i,{guild:'123',user:'43'}));
});
test('pagination and Discord limits',()=>{
  const actions=Array.from({length:45},(_,n)=>({key:String(n).padStart(32,'0'),label:'a'.repeat(88)}));
  const msg=view({...state,actions},1);
  assert.equal(msg.components.length,5);
  assert.equal(msg.components[0].toJSON().components[0].custom_id,'lots:'+actions[20].key);
  assert.equal(msg.components[4].toJSON().components.length,3);
  assert.ok(msg.embeds[0].toJSON().description.length<=4096);
  assert.deepEqual(msg.allowedMentions.parse,[]);
});
test('empty scene can refresh and explains stale buttons',()=>{
  const msg=view({...state,stale:true},9);
  assert.match(msg.embeds[0].toJSON().description,/expired/);
  assert.equal(msg.components[0].toJSON().components[0].custom_id,'lots:p0');
});
