import {ActionRowBuilder, ButtonBuilder, ButtonStyle, EmbedBuilder, escapeMarkdown} from 'discord.js';

const brandOrange = 0xee6827;
const buttonsPerRow = 2;
const actionRows = 4;
const clip = (text, limit) => text.length <= limit ? text : text.slice(0, limit - 1).replace(/[\uD800-\uDBFF]$/, '') + '…';
const readable = (text, limit) => clip(escapeMarkdown(String(text ?? '').trim()), limit);

const locations = {
  'the political district': ['Political District', '🏙️'],
  'the political wilderness': ['Political Wilderness', '🗳️'],
  'the backroom': ['The Backroom', '🎙️'],
  "carter's war room": ["Carter’s War Room", '📋'],
  'communications office': ['Communications Office', '📣'],
  'party headquarters': ['Party Headquarters', '🏦'],
  "chester's": ["Chester’s", '☕'],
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

function makeButton(id, label, emoji, style = ButtonStyle.Secondary) {
  return new ButtonBuilder().setCustomId(id).setLabel(clip(label, 80)).setEmoji(emoji).setStyle(style);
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
  if (Object.hasOwn(locations, normalized)) return locations[normalized];
  if (/^for (5|10) rounds$/.test(normalized)) return [label.replace(/^for /i, ''), '⏩'];
  if (/^until (the bitter )?end$/.test(normalized)) return ['Fight to end', '⏩'];
  return [label, '➡️'];
}

function sceneIcon(title, battle) {
  if (battle) return '⚔️';
  if (/forest/i.test(title)) return '🌲';
  if (/village/i.test(title)) return '🏘️';
  return locations[title.toLowerCase()]?.[1] || '🧭';
}

export function view(stage, requestedPage, characterId, gameUrl) {
  const battle = stage.battle;
  const attackAndFlee = battle
    ? ['attack', 'flee'].flatMap(kind => stage.actions.filter(action => action.kind === kind)).slice(0, buttonsPerRow)
    : [];
  const choices = stage.actions.filter(action => !attackAndFlee.includes(action));
  if (battle) choices.sort((a, b) => Number(b.kind === 'skill') - Number(a.kind === 'skill'));

  const pageSize = (actionRows - (attackAndFlee.length ? 1 : 0)) * buttonsPerRow;
  const pages = Math.max(1, Math.ceil(choices.length / pageSize));
  const page = Math.min(pages - 1, Math.max(0, requestedPage));
  const rows = [];
  const button = (key, label, emoji, style) => makeButton('lots:' + characterId + ':' + key, label, emoji, style);
  const actionButton = action => {
    const [label, emoji] = getActionLabel(action);
    const style = action.kind === 'flee' || (battle && action.kind === 'other')
      ? ButtonStyle.Secondary : ButtonStyle.Primary;
    return button(action.key, label, emoji, style);
  };
  appendRows(rows, attackAndFlee.map(actionButton));
  appendRows(rows, choices.slice(page * pageSize, (page + 1) * pageSize).map(actionButton));

  const nav = new ActionRowBuilder();
  if (page) nav.addComponents(button('p' + (page - 1), 'Prev', '◀️'));
  if (page + 1 < pages) nav.addComponents(button('p' + (page + 1), 'Next', '▶️'));
  nav.addComponents(button('p' + page, 'Refresh', '🔄'), makeButton('lots:r0', 'Characters', '👤'));
  if (gameUrl && (stage.web || stage.actions.length === 0)) {
    nav.addComponents(new ButtonBuilder().setLabel('Web').setEmoji('🌐').setURL(gameUrl).setStyle(ButtonStyle.Link));
  }
  rows.push(nav);

  const notes = [
    readable(stage.text, battle ? 1100 : 2700),
    battle && '🎯 **' + readable(battle.name, 110) + '** · Lv ' + battle.level + ' · ' + battle.hp + '/' + battle.max + ' credibility',
    stage.stale && 'That choice expired. The current scene is shown.',
    stage.web && 'Some controls are available in the web game.',
  ].filter(Boolean);
  const title = stage.title || 'Legend of the Strategists';
  const embed = new EmbedBuilder().setColor(brandOrange)
    .setTitle(clip(sceneIcon(title, battle) + ' ' + title, 256))
    .setFooter({text: clip(stage.name + ' · Level ' + stage.level + (stage.career ? ' · ' + stage.career : '') + (pages > 1 ? ' · Actions ' + (page + 1) + '/' + pages : ''), 240)});
  if (notes.length) embed.setDescription(notes.join('\n\n'));

  const latest = battle?.messages?.filter(Boolean).join('\n');
  if (latest) {
    embed.addFields({name: battle.round ? '📜 Round ' + battle.round : '📜 Latest exchange', value: readable(latest, 1024)});
  }
  embed.addFields(
    {name: '❤️ Credibility', value: '**' + stage.hp + '/' + stage.max + '**', inline: true},
    {name: '⏳ Turns', value: '**' + stage.turns + '**', inline: true},
    {name: '🪙 Money', value: '**' + stage.gold + '**', inline: true},
  );

  return {content: null, embeds: [embed], components: rows, allowedMentions: {parse: []}};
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
  appendRows(components, characters.slice(page * pageSize, (page + 1) * pageSize).map(character =>
    makeButton('lots:c:' + character.id, clip(character.name, 57) + ' · Lv ' + character.level, '👤', ButtonStyle.Primary)
  ));
  if (pages > 1) {
    const nav = new ActionRowBuilder();
    if (page > 0) nav.addComponents(makeButton('lots:r' + (page - 1), 'Prev', '◀️'));
    if (page + 1 < pages) nav.addComponents(makeButton('lots:r' + (page + 1), 'Next', '▶️'));
    components.push(nav);
  }
  const embed = new EmbedBuilder().setColor(brandOrange).setTitle('👤 Choose a character');
  if (pages > 1) embed.setFooter({text: 'Page ' + (page + 1) + '/' + pages});
  return {content: null, embeds: [embed], components, allowedMentions: {parse: []}};
}
