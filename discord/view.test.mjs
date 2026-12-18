import test from 'node:test';
import assert from 'node:assert/strict';
import {view, allowed, roster} from './view.mjs';

const state = {text: '@everyone '.repeat(600), battle: null, name: 'Player', title: 'Forest', actions: []};
const rowsOf = message => message.components.map(row => row.toJSON().components);

test('only the configured server', () => {
  const interaction = {guildId: '123', user: {id: '42'}};
  assert.ok(allowed(interaction, {guild: '123'}));
  assert.ok(!allowed(interaction, {guild: '456'}));
});

test('the village uses short icon buttons, two across', () => {
  const labels = ['The forest', "Bluspring's Warrior Training", "MightyE's weapons", 'Pegasus armors', 'Ye Olde Bank', "The Boar's Head"];
  const message = view({...state, title:'Village square', actions: labels.map((label, key) => ({label,key}))}, 0, 42);
  const rows = rowsOf(message);
  assert.deepEqual(rows.slice(0, 3).map(row => row.map(button => button.label)), [
    ['Forest', 'Training'], ['Weapons', 'Armour'], ['Bank', 'Inn'],
  ]);
  assert.deepEqual(rows[0].map(button => button.emoji.name), ['🌲', '🎯']);
  assert.match(message.embeds[0].toJSON().title, /^🏘️/);
});

test('long lists paginate using buttons, with room for utilities and a website link', () => {
  const actions = Array.from({length:45}, (_, i) => ({key: String(i).padStart(32,'0'), label:'a'.repeat(112)}));
  const message = view({...state, actions, web:true}, 1, 42, 'https://game.example');
  const rows = rowsOf(message);
  assert.deepEqual(rows.map(row => row.length), [2,2,2,2,5]);
  assert.equal(rows[0][0].custom_id, 'lots:42:' + actions[8].key);
  assert.equal(rows[0][0].label.length, 80);
  assert.ok(rows.flat().every(control => control.type === 2));
  assert.equal(rows.at(-1).at(-1).url, 'https://game.example');
  assert.ok(message.embeds[0].toJSON().description.length <= 4096);
  assert.deepEqual(message.allowedMentions.parse, []);
});

test('combat keeps attack and flee in their own row and gives skills and auto-fight distinct icons', () => {
  const actions = [
    {key:'1'.repeat(32), label:'Flee', kind:'flee'},
    {key:'2'.repeat(32), label:'for 5 rounds', kind:'other', group:'Auto'},
    {key:'3'.repeat(32), label:'Attack', kind:'attack'},
    {key:'4'.repeat(32), label:'Use Riposte', kind:'skill', group:'Skills'},
  ];
  const battle = {name:'Goblin',level:2,hp:5,max:10,round:3,messages:['Last hit: ' + 'x'.repeat(1100)]};
  const message = view({...state,actions,battle,hp:18,max:20,turns:7,gold:125,level:2},0,42);
  const [primary, other] = rowsOf(message);
  assert.deepEqual(primary.map(button => button.label), ['Attack','Flee']);
  assert.deepEqual(primary.map(button => button.emoji.name), ['⚔️','🏃']);
  assert.deepEqual(other.map(button => button.label), ['Use Riposte','5 rounds']);
  assert.deepEqual(other.map(button => button.emoji.name), ['✨','⏩']);
  const embed = message.embeds[0].toJSON();
  assert.match(embed.description,/Goblin.*5\/10 credibility/);
  assert.equal(embed.fields[0].name,'📜 Round 3');
  assert.ok(embed.fields[0].value.length <= 1024);
  assert.deepEqual(embed.fields.slice(1), [
    {name:'❤️ Credibility',value:'**18/20**',inline:true},
    {name:'⏳ Turns',value:'**7**',inline:true},
    {name:'🪙 Money',value:'**125**',inline:true},
  ]);
});

test('empty scenes retain refresh and stale feedback', () => {
  const message = view({...state,stale:true},9,42);
  assert.match(message.embeds[0].toJSON().description,/expired/);
  assert.equal(rowsOf(message)[0][0].custom_id,'lots:42:p0');
});

test('all eight character slots are buttons and a larger roster paginates', () => {
  const characters = Array.from({length: 10}, (_, i) => ({id:String(i+1),name:'Character '+(i+1),level:1}));
  const first = rowsOf(roster(characters.slice(0, 8),0,'https://game.example'));
  assert.deepEqual(first.map(row => row.length), [2,2,2,2]);
  assert.equal(first[0][0].custom_id, 'lots:c:1');
  const pageTwo = rowsOf(roster(characters,1,'https://game.example'));
  assert.deepEqual(pageTwo[0].map(button => button.custom_id), ['lots:c:9','lots:c:10']);
  assert.equal(pageTwo[1][0].custom_id,'lots:r0');
});

test('an account without characters gets a direct website button', () => {
  assert.equal(rowsOf(roster([],0,'https://game.example'))[0][0].url, 'https://game.example');
});
