import test from 'node:test';
import {createHmac} from 'node:crypto';
import {once} from 'node:events';
import {hasAssignedRole, patronLookup} from './patron-access.mjs';
import assert from 'node:assert/strict';
import {view, allowed, roster, boardView, presenceView, publicRecordView, mailboxView, mailMessageView, reportMoveFailure} from './view.mjs';
import {MessageFlags} from 'discord.js';

const state = {text: '@everyone '.repeat(600), battle: null, name: 'Player', title: 'Forest', actions: []};
const rowsOf = message => message.components.map(row => row.toJSON().components);

test('a failed Discord move preserves the old controls and sends a private recovery tip', async () => {
  let message;
  const interaction = {
    editReply() { assert.fail('a component failure must not replace the game panel'); },
    async followUp(payload) { message = payload; },
  };
  await reportMoveFailure(interaction, false);
  assert.equal(message.flags, MessageFlags.Ephemeral);
  assert.match(message.content, /Refresh.*before retrying/);
  await reportMoveFailure({async editReply(payload) { message = payload; }}, true);
  assert.match(message.content, /Try \/lots again/);
  assert.deepEqual(message.components, []);
});

test('the Dairy Queen encounter and Blizzard rescue are recognizable in Discord', () => {
  const message = view({...state, scene:'forest', title:'The Centre Street Dairy Queen', text:'The drive-through is open.', endorsement:true}, 0, 42);
  const embed = message.embeds[0].toJSON();
  assert.equal(embed.title, '🍦 The Centre Street Dairy Queen');
  assert.match(embed.description, /Emergency Blizzard ready/);
});

test('all fifteen Morning Briefing entries stay visible even with long text', () => {
  const briefingLines = ['Morning Briefing', 'Showing 16–30 of 30 recent events.',
    ...Array.from({length: 15}, (_, i) => 'Event ' + (i + 16) + ' · ' + '*long_text* '.repeat(35))];
  const message = view({...state, scene: 'news', title: 'The Morning Briefing',
    actions: [{key: '3', label: 'Newer events'}], briefingLines}, 0, 42);
  const description = message.embeds[0].toJSON().description;
  assert.ok(description.length <= 4096);
  assert.ok(description.includes('Event 16 ·'));
  assert.ok(description.includes('Event 30 ·'));
  assert.ok(rowsOf(message).flat().some(button => button.label === 'Newer events'));
});

test('unassigned Discord members and the guild everyone role do not count', () => {
  const guild = '111111111111111111';
  assert.equal(hasAssignedRole(guild, []), false);
  assert.equal(hasAssignedRole(guild, [guild]), false);
  assert.equal(hasAssignedRole(guild, ['server-tag']), false);
  assert.equal(hasAssignedRole(guild, [guild, '222222222222222222']), true);
});

test('the private role check returns only a boolean and authenticates its caller', async () => {
  const id = '123456789123456789';
  let lookups = 0;
  const server = patronLookup('111111111111111111', 'test-secret', member => {
    lookups++;
    assert.equal(member, id);
    return ['222222222222222222'];
  }).listen(0, '127.0.0.1');
  try {
    await once(server, 'listening');
    const url = 'http://127.0.0.1:' + server.address().port + '/member/' + id;
    assert.equal((await fetch(url)).status, 404);
    assert.equal(lookups, 0);
    const signature = createHmac('sha256', 'test-secret').update('lots-discord-role:' + id).digest('hex');
    const response = await fetch(url, {headers: {'X-LOTS-Member-Check': signature}});
    assert.equal(response.status, 200);
    assert.deepEqual(await response.json(), {allowed: true});
    assert.equal(lookups, 1);
  } finally {
    server.close();
  }
});

test('only the configured server', () => {
  const interaction = {guildId: '123', user: {id: '42'}};
  assert.ok(allowed(interaction, {guild: '123'}));
  assert.ok(!allowed(interaction, {guild: '456'}));
});

test('the village uses short icon buttons, two across', () => {
  const labels = ['The forest', "Bluspring's Warrior Training", "MightyE's weapons", 'Pegasus armors', 'Ye Olde Bank', "The Boar's Head"];
  const message = view({...state, title:'Village square', actions: labels.map((label, key) => ({label,key}))}, 0, 42);
  const rows = rowsOf(message);
  assert.deepEqual(rows.slice(0, 4).map(row => row.map(button => button.label)), [
    ['Refresh', 'Characters'], ['Forest', 'Training'], ['Weapons', 'Armour'], ['Bank', 'Inn'],
  ]);
  assert.deepEqual(rows[1].map(button => button.emoji.name), ['🌲', '🎯']);
  assert.match(message.embeds[0].toJSON().title, /^🏘️/);
});

test('long lists paginate using buttons, with room for utilities and a website link', () => {
  const actions = Array.from({length:45}, (_, i) => ({key: String(i).padStart(32,'0'), label:'a'.repeat(112)}));
  const message = view({...state, actions, web:true}, 1, 42, 'https://game.example');
  const rows = rowsOf(message);
  assert.deepEqual(rows.map(row => row.length), [5,2,2,2,2]);
  assert.equal(rows[1][0].custom_id, 'lots:42:' + actions[8].key);
  assert.equal(rows[1][0].label.length, 80);
  assert.ok(rows.flat().every(control => control.type === 2));
  assert.equal(rows[0].at(-1).url, 'https://game.example');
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
  const [, primary, skills, speeds] = rowsOf(message);
  assert.deepEqual(primary.map(button => button.label), ['Attack','Flee']);
  assert.deepEqual(primary.map(button => button.emoji.name), ['⚔️','🏃']);
  assert.deepEqual([...skills, ...speeds].map(button => button.label), ['Use Riposte','5 rounds']);
  assert.deepEqual([...skills, ...speeds].map(button => button.emoji.name), ['✨','⏩']);
  const embed = message.embeds[0].toJSON();
  assert.deepEqual(embed.fields.slice(0,2), [
    {name:'You · Credibility',value:'▰▰▰▰▰▰▰▱\n**18/20**',inline:true},
    {name:'Goblin',value:'▰▰▰▰▱▱▱▱\n**5/10** · Lv 2',inline:true},
  ]);
  assert.equal(embed.fields[2].name,'📜 Round 3');
  assert.ok(embed.fields[2].value.length <= 1024);
  assert.deepEqual(embed.fields.slice(3), [
    {name:'⏳ Turns',value:'**7**',inline:true},
    {name:'🪙 Money',value:'**125**',inline:true},
  ]);
});

test('combat removes only the duplicate intro and preserves exact health at the extremes', () => {
  const message = view({...state, text:'You are in an encounter with Rival.\nYou gained an advantage.',
    hp:1,max:100,battle:{name:'Rival',level:2,hp:0,max:10,round:3,messages:['The round ends.']}},0,42);
  const embed = message.embeds[0].toJSON();
  assert.match(embed.description, /^You gained an advantage/);
  assert.doesNotMatch(embed.description, /You are in an encounter/);
  assert.equal(embed.fields[0].value, '▰▱▱▱▱▱▱▱\n**1/100**');
  assert.equal(embed.fields[1].value, '▱▱▱▱▱▱▱▱\n**0/10** · Lv 2');
});

test('empty scenes retain refresh and stale feedback', () => {
  const message = view({...state,stale:true},9,42);
  assert.match(message.embeds[0].toJSON().description,/expired/);
  assert.equal(rowsOf(message)[0][0].custom_id,'lots:42:p0');
});

test('all five slots are buttons and larger existing rosters remain playable', () => {
  const characters = Array.from({length: 10}, (_, i) => ({id:String(i+1),name:'Character '+(i+1),level:1}));
  const first = rowsOf(roster(characters.slice(0, 8),0,'https://game.example'));
  assert.deepEqual(first.map(row => row.length), [2,2,2,2]);
  const five = rowsOf(roster(characters.slice(0, 5), 0, 'https://game.example'));
  assert.deepEqual(five.flat().map(button => button.custom_id), ['lots:c:1', 'lots:c:2', 'lots:c:3', 'lots:c:4', 'lots:c:5']);
  assert.equal(first[0][0].custom_id, 'lots:c:1');
  const pageTwo = rowsOf(roster(characters,1,'https://game.example'));
  assert.deepEqual(pageTwo[1].map(button => button.custom_id), ['lots:c:9','lots:c:10']);
  assert.equal(pageTwo[0][0].custom_id,'lots:r0');
});

test('an account without characters gets a direct website button', () => {
  assert.equal(rowsOf(roster([],0,'https://game.example'))[0][0].url, 'https://game.example');
});

test('the Public Square keeps the sleep row and puts hunting beside Wilderness', () => {
  const actions = [
    {key:'training',label:'Campaign Training',reference:'lots.location.training'},
    {key:'fields',label:'Look for sleepers in the fields',reference:'lots.rest.list-fields'},
    {key:'sleep',label:'Sleep in the fields',reference:'lots.rest.sleep'},
    {key:'forest',label:'The Political Wilderness',reference:'lots.location.forest'},
  ];
  const rows = rowsOf(view({...state,scene:'village',actions},0,42));
  assert.deepEqual(rows[1].map(button => button.custom_id), ['lots:42:sleep']);
  assert.deepEqual(rows[2].map(button => button.custom_id), ['lots:42:forest','lots:42:fields']);
});

test('the inn landing page keeps only Chester, Leah and the back room', () => {
  const actions = ['The Public Square', 'Talk to Chester', 'Ask Leah about your next move',
    'Patreon Back Room'].map((label, i) => ({key:String(i),label}));
  const rows = rowsOf(view({...state,scene:'inn',actions},0,42));
  assert.deepEqual(rows.slice(1).flat().map(button => button.label),
    ['The Public Square','Talk to Chester','Ask Leah for advice','Patreon Back Room']);
});

test('Chester submenu keeps his story, services and return on the first page', () => {
  const actions = ['Back to the bar', 'Talk shop', 'Rent a room', 'Chester’s special drinks',
    'Leader’s fundraising dinner', 'Ask for an old campaign story',
    'Ask Chester for the room keys'].map((label, i) => ({key:String(i),label}));
  const rows = rowsOf(view({...state,scene:'inn',actions},0,42));
  const labels = rows.slice(1).flat().map(button => button.label);
  assert.equal(labels[0], 'Back to the bar');
  assert.equal(labels.length, 7);
  assert.ok(labels.includes('Old campaign story'));
  assert.ok(labels.includes('Ask Chester for the room keys'));
  assert.ok(rows.length <= 5);
});

test('shop stock comes first with a Public Square exit on every page', () => {
  const town = {key:'town',label:'The Public Square',reference:'lots.location.village'};
  const stock = Array.from({length:15},(_,i)=>({key:String(i),label:'Tactic '+i}));
  for (const scene of ['weapons','armors']) {
    const stage = {...state,scene,actions:[town,...stock]};
    for (let page = 0; page < 3; page++) {
      const rows = rowsOf(view(stage,page,42));
      assert.equal(rows[1][0].label,'Tactic '+(6 * page));
      assert.equal(rows.at(-1)[0].custom_id,'lots:42:town');
      assert.ok(rows.length <= 5);
    }
    const empty = rowsOf(view({...stage,actions:[town]},0,42));
    assert.equal(empty.length,2);
    assert.equal(empty.at(-1)[0].label,'The Public Square');
  }
});

test('shop compares each offer to the equipped tactic on every page', () => {
  const town = {key:'town',label:'The Public Square',reference:'lots.location.village'};
  const actions = Array.from({length:8}, (_, i) => ({
    key:String(i),label:'Stock '+i,shopOffer: i === 1
      ? {name:'A long tactic name '.repeat(8),bonus:5,delta:2,net:450}
      : i === 2 ? {name:'A different line',bonus:3,delta:0,net:12}
      : i === 3 ? {name:'Even Trade',bonus:3,delta:0,net:0}
      : {name:'Angry Email',bonus:1,delta:-2,net:-121},
  }));
  for (const [scene,stat] of [['weapons','Attack'],['armors','Defence']]) {
    const data = {...state,scene,shopGear:{name:'School Council Petition',stat,bonus:3},actions:[town,...actions]};
    const page = view(data,0,42);
    assert.equal(page.embeds[0].toJSON().fields.find(f => f.name === 'Currently equipped').value,
      '**School Council Petition** · '+stat+' +3');
    const labels = rowsOf(page).slice(1,-1).flat().map(b => b.label);
    assert.equal(labels[0], 'Angry Email · −2 '+stat+' · 121 money back');
    assert.ok(labels[1].startsWith('A long tactic name '));
    assert.ok(labels[1].endsWith('… · +2 '+stat+' · 450 money'));
    assert.ok(labels[1].length <= 80);
    assert.equal(labels[2], 'A different line · +0 '+stat+' · 12 money');
    assert.equal(labels[3], 'Even Trade · +0 '+stat+' · No cost');
    const next = view(data,1,42);
    assert.ok(next.embeds[0].toJSON().fields.some(f => f.name === 'Currently equipped'));
    assert.equal(rowsOf(next)[1][0].custom_id,'lots:42:6');
    assert.equal(rowsOf(next).at(-1)[0].custom_id,'lots:42:town');
  }
});

test('the Wilderness opens with encounter choices, then healing and town', () => {
  const stage = {...state, scene: 'forest', title: 'The Political Wilderness'};
  const district = {label:'The Public Square', key:'01', reference:'lots.location.village'};
  const healer = {label:'Crisis Management', key:'02', reference:'lots.location.healer'};
  const encounter = {label:'Look for a political encounter', key:'03', kind:'search'};
  const tougher = {label:'Take on a tougher opponent', key:'04', kind:'search'};
  const after = view({...stage,battle:{name:'A rival',hp:0,max:10},actions:[district,healer,encounter,tougher]},0,42);
  assert.equal(after.embeds[0].toJSON().title, '🌲 The Political Wilderness');
  assert.deepEqual(rowsOf(after).map(row => row.map(button => button.label)), [
    ['Refresh', 'Characters'], ['Look for an encounter', 'Take on a tougher opponent'],
    ['Crisis Management', 'The Public Square'],
  ]);
});

test('boss combat keeps Attack in place and marks Flee unavailable', () => {
  const message = view({...state,scene:'dragon',title:'The Final Challenge',battle:{name:'Boss',hp:8,max:10},
    actions:[{kind:'attack',label:'Attack',key:'1'}]},0,42);
  assert.deepEqual(rowsOf(message)[1].map(button=>button.label),['Attack','Flee']);
  assert.equal(rowsOf(message)[1][1].disabled,true);
  assert.equal(rowsOf(message)[0][0].label,'Refresh');
});

test('the utility row remains stable across pages and stays within Discord limits', () => {
  const actions = Array.from({length:27},(_,i)=>({key:String(i),label:'Option '+i}));
  const stages = {...state,board:'inn',actions,web:true};
  const first = rowsOf(view(stages,0,8,'https://game.example'));
  const second = rowsOf(view(stages,1,8,'https://game.example'));
  assert.ok(first.length <= 5 && second.length <= 5);
  assert.deepEqual(first[0].map(button=>button.label),second[0].map(button=>button.label));
  assert.equal(first[0][3].disabled,true);
});

test('board messages are escaped and controls lead back or to the post form', () => {
  const value = boardView({location:'flowers',title:'Field of Flowers',label:'Read the Flowers',error:null,
    posts:[{author:'*Player*',body:'@everyone **hello**'}]},42);
  const embed = value.embeds[0].toJSON();
  assert.equal(embed.title, '🌼 Field of Flowers · Read the Flowers');
  assert.ok(embed.description.includes('\\*Player\\*'));
  assert.ok(embed.description.includes('\\*\\*hello\\*\\*'));
  assert.deepEqual(value.allowedMentions.parse,[]);
  assert.deepEqual(rowsOf(value)[0].map(b=>b.custom_id),['lots:42:p0','lots:42:bflowers','lots:42:wflowers']);
});

test('War Chest travel and sleep controls have distinct icons', () => {
  const actions = [
    {key:'chest',label:'Party War Chest'},
    {key:'sleep',label:'Sleep in the fields',reference:'lots.rest.sleep'},
    {key:'wake',label:'Wake up'},
    {key:'raid',label:'Break into a room'},
  ];
  const rows = rowsOf(view({...state, actions}, 0, 42));
  assert.equal(rows[1][0].custom_id, 'lots:42:sleep');
  const labels = rows.flat();
  for (const [label, icon] of [['Party War Chest','🏦'], ['Sleep in the fields','💤'],
    ['Wake up','☀️'], ['Break into a room','⚔️']]) {
    assert.equal(labels.find(b => b.label === label).emoji.name, icon);
  }
});


test('campaign standings uses private game interactions, paging and public records', () => {
  const stage = {...state, who:true, board:null, title:'The Public Square'};
  const district = rowsOf(view(stage, 0, 42)).flat();
  assert.equal(district.find(button => button.label === 'Campaign Standings').custom_id, 'lots:42:who');
  const players = [
    {id:3, rank:1, name:'**Alex**', level:3, victories:2, party:'Green', status:'active', lastSeen:'Now'},
    {id:7, rank:2, name:'@everyone', level:7, victories:0, party:'NDP', status:'asleep', lastSeen:'Today'},
  ];
  const list = presenceView({players, view:'all', page:1, pages:2, total:10, allCount:10, activeCount:1, first:1,last:8}, 42);
  const message = list.embeds[0].toJSON();
  assert.match(message.description, /2 wins/);
  assert.match(message.description, /Asleep/);
  assert.ok(message.description.includes('\\*\\*Alex\\*\\*'));
  assert.deepEqual(list.allowedMentions.parse, []);
  const rows = rowsOf(list);
  assert.equal(rows[0][0].custom_id, 'lots:42:p0');
  assert.equal(rows[0][2].custom_id, 'lots:42:whon1');
  assert.equal(rows[1][0].custom_id, 'lots:42:whoprofile');
  assert.equal(rows[1][0].options[0].value, '3');
  assert.equal(rows[2][1].custom_id,'lots:42:whoa2');
  const profile = publicRecordView({profile:{...players[0], bio:'@everyone',career:'Volunteer'}},42,'https://game.example');
  assert.match(profile.embeds[0].toJSON().description, /About this strategist/);
  assert.deepEqual(profile.allowedMentions.parse, []);
  assert.equal(rowsOf(profile)[0][0].custom_id,'lots:42:who');
  assert.ok(rowsOf(profile)[0][2].url.includes('to=**Alex**'));
});

test('navigation component IDs are unique on the first and last action pages', () => {
  const actions = Array.from({length: 17}, (_, i) => ({key: String(i).padStart(32, '0'), label: 'Option ' + i}));
  for (const page of [0, 1, 2]) {
    const ids = rowsOf(view({...state, actions}, page, 42)).flat().map(b => b.custom_id).filter(Boolean);
    assert.equal(new Set(ids).size, ids.length, 'Duplicate component IDs on page ' + page);
  }
});

test('a new day without a current scene still presents Continue', () => {
  const message = view({...state, scene: null, title: 'It is a new day!', text: 'Today, you have 30 turns.',
    actions: [{key:'0'.repeat(32), label:'Continue'}], turns:30}, 0, 42);
  assert.match(message.embeds[0].toJSON().title, /It is a new day/);
  assert.ok(rowsOf(message).flat().some(button => button.label === 'Continue'));
});

test('healing shows the full, affordable and custom amount buttons', () => {
  const keys = ['a','b','c'].map(x => x.repeat(32));
  const message = view({...state, scene:'healer', actions:[
    {key:keys[0], label:'Restore all (21 money)'},
    {key:keys[1], label:'As much as I can afford (4 for 10 money)'},
    {key:keys[2], label:'Custom amount', kind:'heal-custom'},
  ]}, 0, 42);
  const buttons = rowsOf(message).flat();
  assert.ok(buttons.some(b => b.label === 'Restore all (21 money)'));
  assert.ok(buttons.some(b => b.label === 'As much as I can afford (4 for 10 money)'));
  assert.equal(buttons.find(b => b.label === 'Custom amount').custom_id, 'lots:42:h' + keys[2]);
});

test('political exile shows Relevance and remaining Comeback Efforts', () => {
  const message = view({...state, text:'', exile:true, hp:58, max:60, turns:9, scene:'graveyard', comebackSupport:{current:12, required:100},
    battle:{name:'Rival', level:1, hp:52, max:55, messages:[]}}, 0, 42);
  const embed = message.embeds[0].toJSON();
  assert.equal(embed.fields[0].name, 'You · Relevance');
  assert.match(embed.fields[0].value, /58\/60/);
  assert.match(embed.fields[1].value, /52\/55/);
  assert.equal(embed.fields.find(field => field.name === '⏳ Comeback Efforts').value, '**9**');
  assert.equal(embed.fields.find(field => field.name === '📈 Comeback Support').value, '**12/100**');
  const living = view({...state, exile:false, comebackSupport:{current:12, required:100}}, 0, 42).embeds[0].toJSON();
  assert.ok(living.fields.every(field => field.name !== '📈 Comeback Support'));
  assert.ok(embed.fields.every(field => !/exile turns/i.test(field.name)));
});

test('only the three local board payloads add an identified board button', () => {
  for (const [key, label] of [['flowers', 'Read the Flowers'], ['stalkinghorse', 'Table Notes'], ['inn', 'Bar Talk']]) {
    const stage = {...state, scene:key, board:key, boardLabel:label};
    const rows = rowsOf(view(stage, 0, 42)).flat();
    assert.equal(rows.find(button => button.label === label)?.custom_id, 'lots:42:b' + key);
  }
  for (const scene of ['village', 'forest']) {
    const rows = rowsOf(view({...state, scene, board:null, who:scene === 'village'}, 0, 42)).flat();
    assert.ok(rows.every(button => !button.custom_id?.startsWith('lots:42:b')));
  }
});

test('private mail views escape formatting, suppress mentions, and support older notes', () => {
  const inbox = mailboxView({messages:[{id:91, sender_name:'@everyone', subject:'**note**', read_at:null}], older:4, unread:1}, 42);
  const buttons = rowsOf(inbox).flat();
  assert.ok(buttons.some(button => button.custom_id === 'lots:42:mailread91'));
  assert.ok(buttons.some(button => button.custom_id === 'lots:42:mailolder4'));
  assert.deepEqual(inbox.allowedMentions.parse, []);
  assert.ok(inbox.embeds[0].toJSON().description.includes('\\*\\*note\\*\\*'));
  const message = mailMessageView({message:{sender_name:'x', body:'@everyone', subject:'Subject', system_message:1}}, 42);
  assert.match(message.embeds[0].toJSON().description, /System notification/);
  assert.deepEqual(message.allowedMentions.parse, []);
});

test('current podcast release links do not consume action slots', () => {
  const inn = {...state, scene: 'inn', title: 'Chester’s',
    actions: [{key: '1', label: 'Return to the Public Square'}]};
  const before = view(inn, 0, 42);
  const episode = {intro: 'Have you listened to the new Balance of Power yet?',
    title: 'A new episode', url: 'https://shows.acast.com/balanceofpower/episodes/new-episode'};
  const after = view({...inn, podcastReleases: [episode, {...episode, url: 'https://example.test/bad'}]}, 0, 42);
  const fields = after.embeds[0].toJSON().fields;
  assert.equal(fields.length, before.embeds[0].toJSON().fields.length + 1);
  assert.equal(fields.at(-1).name, episode.intro);
  assert.equal(fields.at(-1).value, '[A new episode](https://shows.acast.com/balanceofpower/episodes/new-episode)');
  assert.deepEqual(rowsOf(after), rowsOf(before));
});

test('combat shows the effects and points for visible specialty actions', () => {
  const message = view({...state, text: 'The encounter begins.', battle: {name: 'Opponent', level: 2, hp: 20, max: 20}, actions: [
    {key: 'hit', kind: 'attack', label: 'Attack'},
    {key: 'research', kind: 'skill', label: 'Research Team (1 point)', group: 'Opposition Research (Uses: 1)', hint: 'Deal extra damage each round for 5 rounds.'},
  ]}, 0, 42);
  assert.ok(rowsOf(message).flat().some(button => button.label === 'Research Team (1 point)'));
  assert.ok(message.embeds[0].toJSON().fields.some(field => field.name === 'Opposition Research (Uses: 1)' &&
    field.value === '**Research Team (1 point)**: Deal extra damage each round for 5 rounds.'));
});
