import test from 'node:test';
import assert from 'node:assert/strict';
import {view,allowed,roster} from './view.mjs';
const state = {text:'@everyone '.repeat(600),battle:'x'.repeat(2000),name:'Player',title:'Forest',actions:[]};
test('only the configured server',()=>{
  const i={guildId:'123',user:{id:'42'}};
  assert.ok(allowed(i,{guild:'123',user:'42'}));
  assert.ok(!allowed(i,{guild:'456',user:'42'}));
});
test('pagination and Discord limits',()=>{
  const actions=Array.from({length:45},(_,n)=>({key:String(n).padStart(32,'0'),label:'a'.repeat(88)}));
  const msg=view({...state,actions},1,42);
  assert.equal(msg.components.length,5);
  assert.equal(msg.components[0].toJSON().components[0].custom_id,'lots:42:'+actions[20].key);
  assert.equal(msg.components[4].toJSON().components.length,4);
  assert.ok(msg.embeds[0].toJSON().description.length<=4096);
  assert.deepEqual(msg.allowedMentions.parse,[]);
});
test('empty scene can refresh and explains stale buttons',()=>{
  const msg=view({...state,stale:true},9,42);
  assert.match(msg.embeds[0].toJSON().description,/expired/);
  assert.equal(msg.components[0].toJSON().components[0].custom_id,'lots:42:p0');
});

test('all eight slots are selectable and a larger roster paginates', () => {
  const characters = Array.from({length: 27}, (_, index) => ({
    id: String(index + 1), name: 'Character ' + (index + 1), level: 1,
  }));
  const first = roster(characters.slice(0, 8), 0, 'https://game.example');
  assert.equal(first.components[0].toJSON().components[0].options.length, 8);
  const second = roster(characters, 1, 'https://game.example');
  assert.deepEqual(second.components[0].toJSON().components[0].options.map(option => option.value), ['26', '27']);
  assert.equal(second.components[1].toJSON().components[0].custom_id, 'lots:r0');
});

test('an account without characters gets the website link', () => {
  const message = roster([], 0, 'https://game.example');
  assert.match(message.content, /https:\/\/game\.example/);
  assert.deepEqual(message.components, []);
});
