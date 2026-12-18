import {ActionRowBuilder, ButtonBuilder, ButtonStyle, EmbedBuilder, StringSelectMenuBuilder, escapeMarkdown} from 'discord.js';

const clip = (text, limit) => text.length <= limit ? text : text.slice(0, limit-2).replace(/[\uD800-\uDBFF]$/, '') + '…';
export function allowed(interaction, config) {
  return interaction.guildId === config.guild;
}
// Use menus for longer lists so the combat and navigation rows stay in view.
const menuSize = 25;
const buttonLimit = 5;
const brandOrange = 0xee6827;
const readable = (text, limit) => clip(escapeMarkdown(String(text ?? '').trim()), limit);

export function view(stage, page, characterId, gameUrl) {
  const battle = stage.battle;
  const primary = battle
    ? ['attack', 'flee'].flatMap(kind => stage.actions.filter(action => action.kind === kind)).slice(0, buttonLimit)
    : [];
  const other = stage.actions.filter(action => !primary.includes(action));
  if (battle) other.sort((a, b) => Number(b.kind === 'skill') - Number(a.kind === 'skill'));

  const useMenu = other.length > buttonLimit || (battle && other.length > 0);
  const pages = Math.max(1, Math.ceil(other.length / menuSize));
  page = Math.min(pages - 1, Math.max(0, page));
  const rows = [];
  const button = (key, label, style) => new ButtonBuilder()
    .setCustomId('lots:' + characterId + ':' + key)
    .setLabel(clip(label, 80))
    .setStyle(style);

  if (primary.length) {
    rows.push(new ActionRowBuilder().addComponents(primary.map(action =>
      button(action.key, action.label, action.kind === 'attack' ? ButtonStyle.Primary : ButtonStyle.Secondary)
    )));
  }

  if (useMenu) {
    const hasSkills = other.some(action => action.kind === 'skill');
    const menu = new StringSelectMenuBuilder()
      .setCustomId('lots:' + characterId + ':actions')
      .setPlaceholder(battle ? (hasSkills ? 'Use a skill or choose another action' : 'Other combat actions') : 'Choose an action')
      .addOptions(other.slice(page * menuSize, (page + 1) * menuSize).map(action => ({
        label: clip(action.label || 'Continue', 100),
        value: action.key,
        ...(action.group ? {description: clip(action.group, 100)} : {}),
      })));
    rows.push(new ActionRowBuilder().addComponents(menu));
  } else if (other.length) {
    rows.push(new ActionRowBuilder().addComponents(other.map(action =>
      button(action.key, action.label || 'Continue', ButtonStyle.Primary)
    )));
  }

  const nav = new ActionRowBuilder();
  if (page) nav.addComponents(button('p' + (page - 1), 'Previous', ButtonStyle.Secondary));
  if (page + 1 < pages) nav.addComponents(button('p' + (page + 1), 'Next', ButtonStyle.Secondary));
  nav.addComponents(button('p' + page, 'Refresh', ButtonStyle.Secondary), rosterButton('r0', 'Characters'));
  if (gameUrl && (stage.web || stage.actions.length === 0)) {
    nav.addComponents(new ButtonBuilder().setLabel('Open web game').setURL(gameUrl).setStyle(ButtonStyle.Link));
  }
  rows.push(nav);

  const notes = [
    readable(stage.text, battle ? 1100 : 2700),
    battle && '**Opponent** · ' + readable(battle.name, 110) + ' · Lv ' + battle.level + ' · ' + battle.hp + '/' + battle.max + ' HP',
    stage.stale && 'That choice expired. The current scene is shown.',
    stage.web && 'Some controls are available in the web game.',
  ].filter(Boolean);
  const embed = new EmbedBuilder().setColor(brandOrange)
    .setTitle(clip(stage.title || 'Legend of the Strategists', 256))
    .setFooter({text: clip(stage.name + ' · Level ' + stage.level, 240)});
  if (notes.length) embed.setDescription(notes.join('\n\n'));

  const latest = battle?.messages?.filter(Boolean).join('\n');
  if (latest) {
    embed.addFields({name: battle.round ? 'Round ' + battle.round : 'Latest exchange', value: readable(latest, 1024)});
  }

  embed.addFields(
    {name: 'Health', value: stage.hp + '/' + stage.max, inline: true},
    {name: 'Turns', value: String(stage.turns), inline: true},
    {name: 'Gold', value: String(stage.gold), inline: true},
  );

  return {content: null, embeds: [embed], components: rows, allowedMentions: {parse: []}};
}

function rosterButton(key, label) {
  return new ButtonBuilder().setCustomId('lots:' + key).setLabel(label).setStyle(ButtonStyle.Secondary);
}

export function roster(characters, page, gameUrl) {
  if (characters.length === 0) {
    return {content: 'Create a character on the game website, then run /lots again. ' + gameUrl, embeds: [], components: []};
  }

  const pages = Math.ceil(characters.length / 25);
  page = Math.max(0, Math.min(page, pages - 1));
  const menu = new StringSelectMenuBuilder().setCustomId('lots:character').setPlaceholder('Choose a character')
    .addOptions(characters.slice(page * 25, (page + 1) * 25).map(character => ({
      label: clip(character.name, 100), value: character.id, description: 'Level ' + character.level,
    })));
  const components = [new ActionRowBuilder().addComponents(menu)];
  if (pages > 1) {
    const nav = new ActionRowBuilder();
    if (page > 0) nav.addComponents(rosterButton('r' + (page - 1), 'Previous characters'));
    if (page + 1 < pages) nav.addComponents(rosterButton('r' + (page + 1), 'More characters'));
    components.push(nav);
  }

  return {content: 'Choose which character to play.', embeds: [], components, allowedMentions: {parse: []}};
}
