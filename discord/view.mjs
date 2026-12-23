import {ActionRowBuilder, ButtonBuilder, ButtonStyle, EmbedBuilder, escapeMarkdown, MessageFlags, StringSelectMenuBuilder} from 'discord.js';

const brandOrange = 0xee6827;
const buttonsPerRow = 2;
const actionRows = 4;
const clip = (text, limit) => text.length <= limit ? text : text.slice(0, limit - 1).replace(/[\uD800-\uDBFF]$/, '') + '…';
const readable = (text, limit) => clip(escapeMarkdown(String(text ?? '').trim()), limit);

const locations = {
  'the public square': ['The Public Square', '🏙️'],
  'the political district': ['The Public Square', '🏙️'],
  'the political wilderness': ['Political Wilderness', '🌲'],
  'field of flowers': ['Field of Flowers', '🌼'],
  'stalkinghorse tavern': ['Stalkinghorse Tavern', '🍺'],
  'patreon back room': ['Patreon Back Room', '🔑'],
  'campaign training': ['Campaign Training', '🎯'],
  'the backroom': ['Campaign Training', '🎯'],
  "carter's war room": ["Carter’s War Room", '📋'],
  'communications office': ['Communications Office', '📣'],
  'party headquarters': ['Party War Chest', '🏦'],
  'party war chest': ['Party War Chest', '🏦'],
  "chester's": ["Chester’s", '☕'],
  'ask for an old campaign story': ['Old campaign story', '📖'],
  'ask leah about your next move': ['Ask Leah for advice', '🗺️'],
  'crisis management': ['Crisis Management', '🩹'],
  'face the final campaign challenge': ['Final Challenge', '🏁'],
  'look for a political encounter': ['Look for an encounter', '⚔️'],
  'pick an easy argument': ['Pick an easy argument', '💬'],
  'take on a tougher opponent': ['Take on a tougher opponent', '⚔️'],
  'political purgatory': ['Political Purgatory', '🌘'],
  'the comeback': ['The Comeback', '🌅'],
  'the morning briefing': ['The Morning Briefing', '📰'],
  'hall of political legends': ['Hall of Political Legends', '🏆'],
  'the forest': ['Forest', '🌲'],
  "bluspring's warrior training": ['Training', '🎯'],
  "mightye's weapons": ['Weapons', '⚔️'],
  'pegasus armors': ['Armour', '🛡️'],
  'ye olde bank': ['Bank', '🏦'],
  "the boar's head": ['Inn', '🍺'],
  "healer's hut": ['Healer', '🩹'],
  "the dragon's cave": ['Dragon’s Cave', '🐉'],
  'back to the village': ['Village', '🏘️'],
  'back to the forest': ['Forest', '🌲'],
  'search for a fight': ['Look for a fight', '⚔️'],
};

export function allowed(interaction, config) {
  return interaction.guildId === config.guild;
}

export function reportMoveFailure(interaction, start) {
  if (start) {
    return interaction.editReply({
      content: 'Couldn’t open the game. Try /lots again in a moment.', embeds: [], components: [],
    });
  }
  // Leave the source controls intact. The action might have been saved even
  // if sending its response failed, so ask the player to refresh first.
  return interaction.followUp({
    content: 'Couldn’t update this view. Use Refresh, Back to game, or /lots to check where you are before retrying.',
    flags: MessageFlags.Ephemeral,
  });
}

function makeButton(id, label, emoji, style = ButtonStyle.Secondary) {
  const button = new ButtonBuilder().setCustomId(id).setLabel(clip(label, 80)).setStyle(style);
  return emoji ? button.setEmoji(emoji) : button;
}

function appendRows(rows, buttons) {
  for (let i = 0; i < buttons.length; i += buttonsPerRow) {
    rows.push(new ActionRowBuilder().addComponents(buttons.slice(i, i + buttonsPerRow)));
  }
}

function getActionLabel(action) {
  if (action.kind === 'attack') return [action.label || 'Attack', '⚔️'];
  if (action.kind === 'flee') return [action.label || 'Flee', '🏃'];
  if (action.kind === 'skill') return [action.label || 'Use skill', '✨'];
  const label = action.label?.trim() || 'Continue';
  const normalized = label.toLowerCase();
  if (normalized === 'mail' || normalized.startsWith('mail (')) return [label, '✉️'];
  if (normalized === "campaign standings" || normalized === "who's around") return [label, '👥'];
  if (Object.hasOwn(locations, normalized)) return locations[normalized];
  if (/^(sleep|go to sleep)/.test(normalized)) return [label, '💤'];
  if (normalized === 'wake up') return [label, '☀️'];
  if (normalized === 'break into a room' || normalized.startsWith('challenge ')) return [label, '⚔️'];
  if (/^for (5|10) rounds$/.test(normalized)) return [label.replace(/^for /i, ''), '⏩'];
  if (/^until (the bitter )?end$/.test(normalized)) return ['Fight to end', '⏩'];
  return [label, '➡️'];
}

const travelOrder = [
  'village', 'forest', 'field-sleepers', 'training', 'healer', 'weapons', 'armors', 'bank', 'inn',
  'news', 'halloffame', 'dragon', 'graveyard', 'resurrection',
];
const travelLabels = [
  ['the public square', 'the political district', 'back to the village', 'village square'],
  ['the political wilderness', 'the forest', 'back to the forest'],
  ['look for sleepers in the fields'],
  ['campaign training', 'the backroom', "bluspring's warrior training"], ['crisis management', "healer's hut"],
  ["carter's war room", "mightye's weapons"], ['communications office', 'pegasus armors'],
  ['party war chest', 'party headquarters', 'ye olde bank'], ["chester's", "the boar's head"],
  ['the morning briefing'], ['hall of political legends'], ['face the final campaign challenge'],
  ['political purgatory'], ['the comeback'],
];

function travelRank(action) {
  if (action.reference === 'lots.rest.list-fields') return travelOrder.indexOf('field-sleepers');
  if (action.reference?.startsWith('lots.location.')) {
    const rank = travelOrder.indexOf(action.reference.split('.').at(-1));
    return rank >= 0 ? rank : travelOrder.length;
  }
  return travelLabels.findIndex(labels => labels.includes(action.label?.trim().toLowerCase()));
}

function sceneIcon(title, scene) {
  if (title === 'The Centre Street Dairy Queen') return '🍦';
  if (scene === 'forest' || /forest|wilderness/i.test(title)) return '🌲';
  if (scene === 'dragon') return '🏁';
  if (/village/i.test(title)) return '🏘️';
  return locations[title.toLowerCase()]?.[1] || '🧭';
}

const innPriority = ['back to the bar', 'back to chester', 'talk to chester', 'ask leah about your next move', 'ask for an old campaign story', 'talk shop'];
function innRank(action) {
  const index = innPriority.indexOf(action.label?.trim().toLowerCase());
  return index < 0 ? innPriority.length : index;
}

function actionRowsFor(actions, combat, scene, actionButton, disabledButton) {
  const rows = [];
  const travel = actions.filter(a => travelRank(a) >= 0)
    .sort((a, b) => travelRank(a) - travelRank(b));
  if (combat) {
    const base = ['attack', 'flee'].map(kind => {
      const found = actions.find(a => a.kind === kind);
      return found ? actionButton(found) : disabledButton(kind);
    });
    appendRows(rows, base);
    appendRows(rows, actions.filter(a => a.kind === 'skill').map(actionButton));
    appendRows(rows, actions.filter(a => a.kind !== 'skill' && a.kind !== 'attack' &&
      a.kind !== 'flee' && travelRank(a) < 0).map(actionButton));
    appendRows(rows, travel.map(actionButton));
  } else if (scene === 'forest' && actions.some(a => a.kind === 'search')) {
    appendRows(rows, actions.filter(a => a.kind === 'search').map(actionButton));
    appendRows(rows, actions.filter(a => a.kind !== 'search' && travelRank(a) < 0).map(actionButton));
    appendRows(rows, [...travel.filter(a => travelRank(a) !== 0),
      ...travel.filter(a => travelRank(a) === 0)].map(actionButton));
  } else if (scene === 'inn' && actions.some(a => innRank(a) < innPriority.length)) {
    const sleep = actions.filter(a => a.reference === 'lots.rest.sleep');
    const local = actions.filter(a => travelRank(a) < 0 && a.reference !== 'lots.rest.sleep')
      .sort((a, b) => innRank(a) - innRank(b));
    appendRows(rows, sleep.map(actionButton));
    appendRows(rows, [...travel, ...local].map(actionButton));
  } else {
    // Sleep is an explicit exit, ahead of travel and other local actions.
    const sleep = actions.filter(a => a.reference === 'lots.rest.sleep');
    appendRows(rows, sleep.map(actionButton));
    appendRows(rows, travel.map(actionButton));
    appendRows(rows, actions.filter(a => travelRank(a) < 0 && a.reference !== 'lots.rest.sleep').map(actionButton));
  }
  return rows;
}

const signedBonus = value => value < 0 ? '−' + Math.abs(value) : '+' + value;

function shopOfferLabel(offer, stat) {
  const price = offer.net < 0 ? Math.abs(offer.net) + ' money back'
    : offer.net === 0 ? 'No cost' : offer.net + ' money';
  const suffix = ' · ' + signedBonus(offer.delta) + ' ' + stat + ' · ' + price;
  // Shorten only the name so the comparison and trade-in price stay visible.
  return clip(offer.name, Math.max(1, 80 - suffix.length)) + suffix;
}

function fightMeter(hp, max) {
  if (!Number.isFinite(hp) || !Number.isFinite(max) || max <= 0) return '—';
  const segments = 8;
  const filled = hp <= 0 ? 0 : hp >= max ? segments
    : Math.max(1, Math.min(segments - 1, Math.round(hp / max * segments)));
  return '▰'.repeat(filled) + '▱'.repeat(segments - filled) + '\n**' + hp + '/' + max + '**';
}

export function view(stage, requestedPage, characterId, gameUrl) {
  const battle = stage.battle;
  const combat = Boolean(battle && Number(battle.hp) > 0 && stage.actions.some(a => a.kind === 'attack'));
  const button = (key, label, emoji, style) => makeButton('lots:' + characterId + ':' + key, label, emoji, style);
  const actionButton = action => {
    if (action.kind === 'heal-custom') return button('h' + action.key, 'Custom amount', '🩹', ButtonStyle.Primary);
    if (stage.shopGear && action.shopOffer) {
      const offer = action.shopOffer;
      return button(action.key, shopOfferLabel(offer, stage.shopGear.stat),
        undefined,
        offer.delta > 0 ? ButtonStyle.Primary : ButtonStyle.Secondary);
    }
    const [label, emoji] = getActionLabel(action);
    const style = action.kind === 'attack' || (!combat && travelRank(action) < 0)
      ? ButtonStyle.Primary : ButtonStyle.Secondary;
    return button(action.key, label, emoji, style);
  };
  const disabled = kind => button('unavailable-' + kind, kind === 'attack' ? 'Attack' : 'Flee', kind === 'attack' ? '⚔️' : '🏃').setDisabled(true);
  const presence = stage.who === true && !combat;
  const actions = presence
    ? [...stage.actions, {key:'who', label:'Campaign Standings'},
      {key:'mail', label:stage.mailUnread ? 'Mail (' + stage.mailUnread + ')' : 'Mail'}]
    : stage.actions;
  const shopExit = !combat && ['weapons', 'armors'].includes(stage.scene)
    ? actions.find(a => travelRank(a) === 0) : null;
  const localActions = shopExit ? actions.filter(a => a !== shopExit) : actions;
  const actionGrid = actionRowsFor(localActions, combat, stage.scene, actionButton, disabled);
  const pinned = combat ? actionGrid.shift() : null;
  const exitRow = shopExit ? new ActionRowBuilder().addComponents(actionButton(shopExit)) : null;
  const pageSize = actionRows - Number(Boolean(pinned)) - Number(Boolean(exitRow));
  const pages = Math.max(1, Math.ceil(actionGrid.length / pageSize));
  const page = Math.min(pages - 1, Math.max(0, requestedPage));

  // Utilities always occupy the same top row, even when the scene changes height.
  const nav = new ActionRowBuilder().addComponents(
    button('p' + page, 'Refresh', '🔄'),
    makeButton('lots:r0', 'Characters', '👤'),
  );
  if (stage.board && !combat) nav.addComponents(button('b' + stage.board, stage.boardLabel || 'Board', '💬'));
  if (pages > 1) {
    // Discord requires unique custom IDs even for disabled buttons.
    nav.addComponents(button(page === 0 ? 'unavailable-prev' : 'p' + (page - 1), 'Prev', '◀️').setDisabled(page === 0));
    nav.addComponents(button(page + 1 === pages ? 'unavailable-next' : 'p' + (page + 1), 'Next', '▶️').setDisabled(page + 1 === pages));
  }
  const needsWeb = gameUrl && (stage.web || stage.actions.length === 0);
  if (needsWeb && nav.components.length < 5) {
    nav.addComponents(new ButtonBuilder().setLabel('Web').setEmoji('🌐').setURL(gameUrl).setStyle(ButtonStyle.Link));
  }
  const rows = [nav, ...(pinned ? [pinned] : []),
    ...actionGrid.slice(page * pageSize, (page + 1) * pageSize), ...(exitRow ? [exitRow] : [])];

  // Keep all fifteen news entries visible even if individual lines are long.
  const encounterIntro = battle ? 'You are in an encounter with ' + battle.name + '.' : null;
  const sceneCopy = String(stage.text ?? '').split('\n').filter(line => line.trim() !== encounterIntro).join('\n');
  const sceneText = Array.isArray(stage.briefingLines)
    ? stage.briefingLines.slice(0, 17).map(line => readable(String(line).replace(/\s+/g, ' '), 225)).join('\n')
    : readable(sceneCopy, battle ? 1100 : 2700);
  const notes = [
    sceneText,
    stage.endorsement && '🍦 Emergency Blizzard ready.',
    stage.mailUnread > 0 && '✉️ ' + stage.mailUnread + ' unread in-game ' + (stage.mailUnread === 1 ? 'note' : 'notes') + '.',
    stage.stale && 'That choice expired. The current scene is shown.',
    stage.web && (needsWeb && nav.components.length === 5 && stage.board && pages > 1
      ? 'Some controls are available in the [web game](' + gameUrl + ').'
      : 'Some controls are available in the web game.'),
  ].filter(Boolean);
  const title = stage.title || 'Legend of the Strategists';
  const embed = new EmbedBuilder().setColor(brandOrange)
    .setTitle(clip(sceneIcon(title, stage.scene) + ' ' + title, 256))
    .setFooter({text: clip(stage.name + ' · Level ' + stage.level + (stage.career ? ' · ' + stage.career : '') + (pages > 1 ? ' · Actions ' + (page + 1) + '/' + pages : ''), 240)});
  if (notes.length) embed.setDescription(notes.join('\n\n'));

  if (battle) {
    const rival = readable(battle.name || 'Opponent', 105);
    const level = Number.isFinite(battle.level) ? ' · Lv ' + battle.level : '';
    embed.addFields(
      {name: stage.exile ? 'You · Relevance' : 'You · Credibility', value: fightMeter(stage.hp, stage.max), inline: true},
      {name: rival, value: fightMeter(battle.hp, battle.max) + level, inline: true},
    );
    const latest = battle.messages?.filter(Boolean).join('\n');
    if (latest) {
      embed.addFields({name: battle.round ? '📜 Round ' + battle.round : '📜 Latest exchange', value: readable(latest, 1024)});
    }
  }

  if (stage.shopGear) {
    const {name, stat, bonus} = stage.shopGear;
    embed.addFields({name: 'Currently equipped', value: '**' + readable(name, 160)
      + '** · ' + stat + ' ' + signedBonus(bonus)});
  }

  const visibleIds = new Set(rows.flatMap(row => row.components.map(button => button.data.custom_id)));
  const skillHints = combat ? actions.filter(action => action.kind === 'skill' && action.hint &&
    visibleIds.has('lots:' + characterId + ':' + action.key)) : [];
  if (skillHints.length) {
    const groups = [...new Set(skillHints.map(action => action.group).filter(Boolean))];
    embed.addFields({name: readable(groups.join(' · ') || 'Skill effects', 256),
      value: clip(skillHints.map(action => '**' + readable(action.label, 80) + '**: ' + readable(action.hint, 140)).join('\n'), 1024)});
  }

  if (!battle) {
    embed.addFields({name: stage.exile ? '📣 Relevance' : '❤️ Credibility',
      value: '**' + stage.hp + '/' + stage.max + '**', inline: true});
  }
  embed.addFields(
    {name: stage.exile ? '⏳ Comeback Efforts' : '⏳ Turns', value: '**' + stage.turns + '**', inline: true},
    {name: '🪙 Money', value: '**' + stage.gold + '**', inline: true},
  );

  if (stage.exile && stage.comebackSupport) {
    const {current, required} = stage.comebackSupport;
    embed.addFields({name: '📈 Comeback Support', value: '**' + current + '/' + required + '**', inline: true});
  }

  // These descriptive links are not game controls; they consume no action slots.
  for (const episode of (stage.podcastReleases ?? []).slice(0, 3)) {
    if (!/^https:\/\/shows\.acast\.com\/(strategistspod|balanceofpower|ministry-of-podcasts)\/episodes\/[a-z0-9_-]{1,180}$/i.test(episode.url)) continue;
    embed.addFields({name: readable(episode.intro, 180), value: '[' + readable(episode.title, 180) + '](' + episode.url + ')'});
  }

  return {content: null, embeds: [embed], components: rows, allowedMentions: {parse: []}};
}

export function mailboxView(result, characterId) {
  const prefix = 'lots:' + characterId + ':mail';
  const button = (op, label, icon) => makeButton(prefix + op, label, icon);
  const head = new ActionRowBuilder().addComponents(button('compose', 'Write note', '✍️'),
    button('', 'Newest', '🔄'), makeButton('lots:' + characterId + ':p0', 'Back to game', '↩️'));
  if (result.older) head.addComponents(button('older' + result.older, 'Older notes', '▶️'));
  const rows = [head];
  const lines = [];
  const buttons = [];
  for (const [index, message] of result.messages.slice(0, 8).entries()) {
    const ordinal = index + 1;
    lines.push(ordinal + '. ' + (message.read_at == null ? '🔵 ' : '') +
      '**' + readable(message.subject, 85) + '** · ' + readable(Number(message.system_message) === 1 ? 'System notification' : message.sender_name, 55));
    buttons.push(button('read' + message.id, 'Read ' + ordinal, '✉️'));
  }
  for (let i = 0; i < buttons.length; i += 4) rows.push(new ActionRowBuilder().addComponents(buttons.slice(i, i + 4)));
  const description = [result.error && readable(result.error, 180), result.sent && 'Note sent.',
    lines.length ? lines.join('\n') : 'No notes on this page.'].filter(Boolean).join('\n\n');
  const embed = new EmbedBuilder().setColor(brandOrange)
    .setTitle('✉️ Character Mail' + (result.unread ? ' · ' + result.unread + ' unread' : '')).setDescription(description);
  return {content: null, embeds: [embed], components: rows, allowedMentions: {parse: []}};
}

export function mailMessageView(result, characterId) {
  const message = result.message;
  const embed = new EmbedBuilder().setColor(brandOrange).setTitle(readable(message.subject, 200))
    .setDescription('From **' + readable(Number(message.system_message) === 1 ? 'System notification' : message.sender_name, 75) + '**\n\n' + readable(message.body, 3600));
  const row = new ActionRowBuilder().addComponents(makeButton('lots:' + characterId + ':mail', 'Back to inbox', '↩️'));
  return {content: null, embeds:[embed], components:[row], allowedMentions:{parse:[]}};
}

const standingsLabels = {active: 'Active', asleep: 'Asleep', exiled: 'Exiled', offline: 'Offline'};
const standingsCodes = {all:'a', active:'n', legends:'l'};
const standingsStatus = player => standingsLabels[player.status] || 'Offline';

export function presenceView(result, characterId) {
  const prefix = 'lots:' + characterId + ':who';
  const page = Math.max(1, Number(result.page) || 1);
  const pages = Math.max(1, Number(result.pages) || 1);
  const current = result.view || 'all';
  const button = (view, label, icon) => makeButton(prefix + standingsCodes[view] + '1', label, icon,
      view === current ? ButtonStyle.Primary : ButtonStyle.Secondary);
  const lines = result.players.slice(0, 8).map(player =>
    '**' + Number(player.rank) + '. ' + readable(player.name, 55) + '**' + (player.self ? ' (you)' : '') +
    ' · Lv ' + Number(player.level) + ' · ' + Number(player.victories) + ' ' +
    (Number(player.victories) === 1 ? 'win' : 'wins') + '\n' +
    readable(player.party, 40) + ' · ' + standingsStatus(player) + ' · ' + readable(player.lastSeen, 25),
  );
  const embed = new EmbedBuilder().setColor(brandOrange)
    .setTitle(current === 'legends' ? '🏆 Hall of Political Legends' : '👥 Campaign Standings')
    .setDescription([result.error && readable(result.error, 150), lines.length ? lines.join('\n\n') :
      current === 'legends' ? 'No campaign victories yet.' : 'No strategists in this view.'].filter(Boolean).join('\n\n'))
    .setFooter({text:'Showing ' + (result.first || 0) + '–' + (result.last || 0) + ' of ' + (result.total || 0) + ' · Page ' + page + '/' + pages});
  const components = [new ActionRowBuilder().addComponents(
    makeButton('lots:' + characterId + ':p0', 'Back to game', '↩️'),
    button('all', 'All ' + (result.allCount || 0), '👥'),
    button('active', 'Active ' + (result.activeCount || 0), '🟢'),
    button('legends', 'Legends', '🏆'),
  )];
  if (result.players.length) {
    const options = result.players.slice(0, 8).map(player => ({
      label:clip(String(player.name ?? '').trim(), 100), value:String(player.id),
      description:clip('Level ' + player.level + ' · ' + player.victories + ' wins', 100),
    }));
    components.push(new ActionRowBuilder().addComponents(new StringSelectMenuBuilder()
      .setCustomId(prefix + 'profile').setPlaceholder('View a public record').addOptions(options)));
  }
  if (pages > 1) {
    const code = standingsCodes[current] || 'a';
    // Disabled buttons must still have distinct IDs.
    components.push(new ActionRowBuilder().addComponents(
      makeButton(prefix + (page === 1 ? 'prev-disabled' : code + (page - 1)), 'Previous', '◀️').setDisabled(page === 1),
      makeButton(prefix + (page === pages ? 'next-disabled' : code + (page + 1)), 'Next', '▶️').setDisabled(page === pages)));
  }
  return {content:null, embeds:[embed], components, allowedMentions:{parse:[]}};
}

export function publicRecordView(result, characterId, gameUrl) {
  const p = result.profile;
  const embed = new EmbedBuilder().setColor(brandOrange).setTitle(readable(p.name, 100))
    .setDescription('**' + readable(p.career, 75) + '** · ' + readable(p.party, 50) + '\n' +
      'Level ' + Number(p.level) + ' · ' + Number(p.victories) + ' campaign ' + (Number(p.victories) === 1 ? 'victory' : 'victories') +
      '\n' + standingsStatus(p) + ' · Last seen: ' + readable(p.lastSeen, 35) +
      '\n\n**About this strategist**\n' + (p.bio ? readable(p.bio, 500) : 'No public bio yet.'));
  const row = new ActionRowBuilder().addComponents(makeButton('lots:' + characterId + ':who', 'Back to standings', '↩️'));
  if (!p.self) row.addComponents(makeButton('lots:' + characterId + ':mailcompose', 'Write note', '✉️'));
  if (gameUrl) {
    const base = gameUrl.replace(/\/$/, '') + '/game/' + characterId;
    const url = p.self ? base + '/who/' + p.id : base + '/mail?to=' + encodeURIComponent(p.name) + '#lots-mail-recipient';
    row.addComponents(new ButtonBuilder().setLabel(p.self ? 'Edit bio on web' : 'Mail on web').setURL(url).setStyle(ButtonStyle.Link));
  }
  return {content:null, embeds:[embed], components:[row], allowedMentions:{parse:[]}};
}

export function boardView(board, characterId) {
  const button = (kind, label, emoji, style) => makeButton(
    'lots:' + characterId + ':' + kind, label, emoji, style,
  );
  const posts = board.posts.map(post =>
    '**' + readable(post.author, 55) + '**: ' + readable(post.body, 380),
  );
  const description = [
    board.error && readable(board.error, 150),
    'Shared with players in this location on web and Discord.',
    posts.length ? posts.join('\n\n') : 'No posts yet.',
  ].filter(Boolean).join('\n\n');
  const embed = new EmbedBuilder().setColor(brandOrange)
    .setTitle(clip(sceneIcon(board.title, board.location) + ' ' + board.title + ' · ' + (board.label || 'Comment Board'), 256))
    .setDescription(clip(description, 4096));
  return {content: null, embeds: [embed], components: [new ActionRowBuilder().addComponents(
    button('p0', 'Back to game', '↩️'),
    button('b' + board.location, 'Refresh', '🔄'),
    button('w' + board.location, 'Post', '✍️', ButtonStyle.Primary),
  )], allowedMentions: {parse: []}};
}

export function roster(characters, requestedPage, gameUrl) {
  if (characters.length === 0) {
    const components = gameUrl ? [new ActionRowBuilder().addComponents(
      new ButtonBuilder().setLabel('Create a character').setEmoji('🌐').setURL(gameUrl).setStyle(ButtonStyle.Link),
    )] : [];
    return {content: 'Create a character on the game website, then run /lots again.', embeds: [], components, allowedMentions: {parse: []}};
  }

  const pageSize = actionRows * buttonsPerRow;
  const pages = Math.ceil(characters.length / pageSize);
  const page = Math.max(0, Math.min(requestedPage, pages - 1));
  const components = [];
  if (pages > 1) {
    components.push(new ActionRowBuilder().addComponents(
      makeButton('lots:r' + Math.max(0, page - 1), 'Prev', '◀️').setDisabled(page === 0),
      makeButton('lots:r' + Math.min(pages - 1, page + 1), 'Next', '▶️').setDisabled(page + 1 === pages),
    ));
  }
  appendRows(components, characters.slice(page * pageSize, (page + 1) * pageSize).map(character =>
    makeButton('lots:c:' + character.id, clip(character.name, 57) + ' · Lv ' + character.level, '👤', ButtonStyle.Primary)
  ));
  const embed = new EmbedBuilder().setColor(brandOrange).setTitle('👤 Choose a character');
  if (pages > 1) embed.setFooter({text: 'Page ' + (page + 1) + '/' + pages});
  return {content: null, embeds: [embed], components, allowedMentions: {parse: []}};
}
