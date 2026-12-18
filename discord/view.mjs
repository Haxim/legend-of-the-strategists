import {ActionRowBuilder, ButtonBuilder, ButtonStyle, EmbedBuilder, escapeMarkdown} from 'discord.js';

const clip = (text, limit) => text.length <= limit ? text : text.slice(0, limit-2).replace(/[\uD800-\uDBFF]$/, '') + '…';
export function allowed(interaction, config) {
  return interaction.guildId === config.guild && interaction.user.id === config.user;
}
export function view(stage, page = 0) {
  const actions = stage.actions;
  const pages = Math.max(1, Math.ceil(actions.length / 20));
  page = Math.min(pages-1, Math.max(0, page));
  const rows = [];
  const button = (key, label, style = ButtonStyle.Primary) =>
    new ButtonBuilder().setCustomId('lots:' + key).setLabel(clip(label,80)).setStyle(style);
  const current = actions.slice(page*20, page*20+20);
  for (let i=0; i<current.length; i+=5) {
    rows.push(new ActionRowBuilder().addComponents(current.slice(i,i+5).map(a => button(a.key,a.label))));
  }
  const nav = new ActionRowBuilder();
  if (page) nav.addComponents(button('p'+(page-1),'Previous',ButtonStyle.Secondary));
  nav.addComponents(button('p'+page, 'Refresh', ButtonStyle.Secondary));
  if (page+1<pages) nav.addComponents(button('p'+(page+1),'Next',ButtonStyle.Secondary));
  rows.push(nav);
  const body = [
    stage.stale && 'That choice expired. Here is the current scene.',
    clip(escapeMarkdown(stage.text),2700),
    clip(escapeMarkdown(stage.battle),1000),
    (stage.web || !actions.length) && 'Open the web game for additional controls, then press Refresh.'
  ].filter(Boolean).join('\n\n');
  const embed = new EmbedBuilder().setColor(0xee6827)
    .setTitle(clip(stage.title || 'Legend of the Strategists',256))
    .setDescription(body || 'Choose your next move.')
    .setFooter({text: clip(stage.name + ' • Lv ' + stage.level + ' • HP ' + stage.hp + '/' + stage.max +
      ' • Turns ' + stage.turns + ' • Gold ' + stage.gold, 500)});
  return {embeds:[embed],components:rows,allowedMentions:{parse:[]}};
}
