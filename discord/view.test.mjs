import test from 'node:test';
import assert from 'node:assert/strict';
import {view,allowed,roster} from './view.mjs';
const state = {text:'@everyone '.repeat(600),battle:null,name:'Player',title:'Forest',actions:[]};
test('only the configured server',()=>{
  const i={guildId:'123',user:{id:'42'}};
  assert.ok(allowed(i,{guild:'123',user:'42'}));
  assert.ok(!allowed(i,{guild:'456',user:'42'}));
});
test('long lists paginate through an action menu',()=>{
  const actions=Array.from({length:45},(_,n)=>({key:String(n).padStart(32,'0'),label:'a'.repeat(112),group:'Places'}));
  const msg=view({...state,actions},1,42);
  const menu=msg.components[0].toJSON().components[0];
  assert.equal(menu.custom_id,'lots:42:actions');
  assert.equal(menu.options.length,20);
  assert.equal(menu.options[0].value,actions[25].key);
  assert.equal(menu.options[0].description,'Places');
  assert.equal(msg.components[1].toJSON().components.length,3);
  assert.ok(msg.embeds[0].toJSON().description.length<=4096);
  assert.deepEqual(msg.allowedMentions.parse,[]);
});

test('combat prioritizes attack and flee, then skills, with compact stats',()=>{
  const actions = [
    {key:'1'.repeat(32), label:'Flee', kind:'flee'},
    {key:'2'.repeat(32), label:'Five rounds', kind:'other', group:'Auto'},
    {key:'3'.repeat(32), label:'Attack', kind:'attack'},
    {key:'4'.repeat(32), label:'Use Riposte', kind:'skill', group:'Skills'},
  ];
  const battle={name:'Goblin',level:2,hp:5,max:10,round:3,messages:['Last hit: ' + 'x'.repeat(1100)]};
  const message=view({...state,actions,battle,hp:18,max:20,turns:7,gold:125,level:2},0,42);
  const [primary,more]=message.components.map(row=>row.toJSON().components);
  assert.deepEqual(primary.map(button=>button.label),['Attack','Flee']);
  assert.equal(more[0].options[0].label,'Use Riposte');
  assert.equal(more[0].options[0].value,actions[3].key);
  const embed=message.embeds[0].toJSON();
  assert.match(embed.description,/Goblin.*5\/10 HP/);
  assert.equal(embed.fields[0].name,'Round 3');
  assert.ok(embed.fields[0].value.length<=1024);
  assert.deepEqual(embed.fields.slice(1),[
    {name:'Health',value:'18/20',inline:true},
    {name:'Turns',value:'7',inline:true},
    {name:'Gold',value:'125',inline:true},
  ]);
});

test('web-only controls have a direct website button',()=>{
  const message=view({...state,web:true},0,1,'https://game.example');
  assert.equal(message.components[0].toJSON().components.at(-1).url,'https://game.example');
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
