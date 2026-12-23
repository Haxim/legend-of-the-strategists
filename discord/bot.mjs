import {ActionRowBuilder, Client, Events, GatewayIntentBits, MessageFlags, ModalBuilder,
  Routes, TextInputBuilder, TextInputStyle} from 'discord.js';
import {execFile} from 'node:child_process';
import {promisify} from 'node:util';
import {patronLookup} from './patron-access.mjs';
import {view, roster, boardView, presenceView, publicRecordView, mailboxView, mailMessageView, allowed, reportMoveFailure} from './view.mjs';

const config = {
  guild: process.env.LOTS_GUILD,
  gameUrl: process.env.LOTS_WEB_URL || 'https://game.thestrategists.ca',
};
const token = process.env.LOTS_BOT_TOKEN;
delete process.env.LOTS_BOT_TOKEN;
if (!token || !/^\d{17,20}$/.test(config.guild)) throw Error('Check LOTS environment settings');
const execute = promisify(execFile);
const client = new Client({intents:[GatewayIntentBits.Guilds]});
client.once(Events.ClientReady, async () => {
  try {
    const guild = await client.guilds.fetch(config.guild);
    await guild.commands.create({name:'lots',description:'Choose a character and play Legend of the Strategists privately'});
    patronLookup(config.guild, process.env.APP_SECRET, async id =>
      (await client.rest.get(Routes.guildMember(config.guild, id))).roles,
    ).on('error', () => console.error('Patron room role check unavailable')).listen(9797, '0.0.0.0');
    console.log('Ready for /lots in the configured server');
  } catch { console.error('Check the guild ID and app installation'); process.exit(1); }
});

const busy = new Set();
async function handle(i) {
  const start = i.isChatInputCommand() && i.commandName === 'lots';
  const select = i.isStringSelectMenu() && i.customId === 'lots:character' && /^[1-9]\d{0,9}$/.test(i.values[0]);
  const pick = i.isButton() && /^lots:c:[1-9]\d{0,9}$/.test(i.customId);
  const rosterPage = i.isButton() && /^lots:r\d{1,5}$/.test(i.customId);
  const actionMenu = i.isStringSelectMenu() && /^lots:[1-9]\d{0,9}:actions$/.test(i.customId)
    && /^[a-f0-9]{32}$/.test(i.values[0]);
  const action = i.isButton() && /^lots:[1-9]\d{0,9}:([a-f0-9]{32}|p\d{1,5})$/.test(i.customId);
  const healMatch = /^lots:([1-9]\d{0,9}):([hs])([a-f0-9]{32})$/.exec(i.customId ?? '');
  const healOpen = i.isButton() && healMatch?.[2] === 'h';
  const healSubmit = i.isModalSubmit() && i.isFromMessage() && healMatch?.[2] === 's';
  const presenceMatch = /^lots:([1-9]\d{0,9}):who(?:([anl])([1-9]\d{0,4}))?$/.exec(i.customId ?? '');
  const profileMatch = /^lots:([1-9]\d{0,9}):whoprofile$/.exec(i.customId ?? '');
  const presence = Boolean(i.isButton() && presenceMatch);
  const profileSelect = Boolean(i.isStringSelectMenu() && profileMatch && /^[1-9]\d{0,9}$/.test(i.values[0]));
  const mailMatch = /^lots:([1-9]\d{0,9}):mail(compose|send|read[1-9]\d{0,9}|older[1-9]\d{0,9})?$/.exec(i.customId ?? '');
  const mailOpen = Boolean(mailMatch && i.isButton() && mailMatch[2] !== 'send');
  const mailSend = Boolean(mailMatch?.[2] === 'send' && i.isModalSubmit() && i.isFromMessage());
  const boardMatch = /^lots:([1-9]\d{0,9}):([bwm])(village|forest|inn|flowers|stalkinghorse|patronroom|graveyard)$/.exec(i.customId ?? '');
  const boardOpen = i.isButton() && boardMatch?.[2] === 'b';
  const boardWrite = i.isButton() && boardMatch?.[2] === 'w';
  const boardPost = i.isModalSubmit() && i.isFromMessage() && boardMatch?.[2] === 'm';
  if (!start && !select && !pick && !rosterPage && !action && !actionMenu && !boardOpen && !boardWrite && !boardPost && !presence && !profileSelect && !mailOpen && !mailSend && !healOpen && !healSubmit) return;

  const reply = content => i.reply({content,flags:MessageFlags.Ephemeral});
  if (!allowed(i,config)) return reply('This game is available in its configured server.');
  if (boardMatch && ['village', 'forest'].includes(boardMatch[3])) {
    return reply('That board has closed. Look for a local board when you’re inside a gathering place.');
  }
  const discordId = i.user.id;
  if (healOpen) {
    const input = new TextInputBuilder().setCustomId('amount').setLabel('Credibility to restore')
      .setStyle(TextInputStyle.Short).setMaxLength(9).setRequired(true);
    const modal = new ModalBuilder().setCustomId('lots:' + healMatch[1] + ':s' + healMatch[3])
      .setTitle('Custom recovery').addComponents(new ActionRowBuilder().addComponents(input));
    return i.showModal(modal);
  }
  const healAmount = healSubmit ? i.fields.getTextInputValue('amount').trim() : null;
  if (healSubmit && !/^[0-9]{1,9}$/.test(healAmount)) return reply('Enter a positive whole number.');
  if (mailOpen && mailMatch[2] === 'compose') {
    const input = (key, label, max, style) => new ActionRowBuilder().addComponents(new TextInputBuilder()
      .setCustomId(key).setLabel(label).setMaxLength(max).setStyle(style).setRequired(true));
    const modal = new ModalBuilder().setCustomId('lots:' + mailMatch[1] + ':mailsend').setTitle('Write a private note')
      .addComponents(input('recipient', 'Recipient’s character name', 50, TextInputStyle.Short),
        input('subject', 'Subject', 70, TextInputStyle.Short), input('body', 'Message', 1200, TextInputStyle.Paragraph));
    return i.showModal(modal);
  }
  if (boardWrite) {
    const body = new TextInputBuilder().setCustomId('body').setLabel('Message visible to players here')
      .setStyle(TextInputStyle.Paragraph).setMaxLength(400).setRequired(true);
    const modal = new ModalBuilder()
      .setCustomId('lots:' + boardMatch[1] + ':m' + boardMatch[3]).setTitle('Post to the comment board')
      .addComponents(new ActionRowBuilder().addComponents(body));
    return i.showModal(modal);
  }
  if (busy.has(discordId)) return reply('One move is still processing. Refresh shortly.');
  busy.add(discordId);
  try {
    if (start) await i.deferReply({flags:MessageFlags.Ephemeral});
    else await i.deferUpdate();

    const [, selectedId, buttonKey] = action || actionMenu || presence ? i.customId.split(':') : [];
    const key = healSubmit ? healMatch[3] : actionMenu ? i.values[0] : buttonKey;
    const characterId = profileSelect ? profileMatch[1] : healSubmit ? healMatch[1] : mailOpen || mailSend ? mailMatch[1] : boardOpen || boardPost ? boardMatch[1]
      : pick ? i.customId.slice(7) : select ? i.values[0] : selectedId;
    const args = ['bin/console','lots:discord','--no-interaction','--no-ansi',discordId];
    if (characterId) args.push(characterId);
    if (mailOpen || mailSend) args.push('--mail=' + (mailMatch[2] || 'inbox').replace(/^(read|older)(\d+)$/, '$1-$2'));
    else if (profileSelect) args.push('--standings=profile-' + i.values[0]);
    else if (presence) args.push('--standings=' + ({a:'all',n:'active',l:'legends'}[presenceMatch[2]] || 'all') + '-' + (presenceMatch[3] || '1'));
    else if (key && !key.startsWith('p')) args.push(key);

    if (healSubmit) args.push('--heal-amount=' + healAmount);
    if (boardOpen || boardPost) args.push('--board=' + boardMatch[3]);
    if (boardPost) args.push('--post');
    const command = execute('php',args,{timeout:45000,maxBuffer:2097152});
    if (mailSend) {
      command.child.stdin.on('error', () => {});
      command.child.stdin.end(JSON.stringify(Object.fromEntries(['recipient','subject','body']
        .map(key => [key, i.fields.getTextInputValue(key)]))));
    }
    if (boardPost) {
      command.child.stdin.on('error', () => {});
      command.child.stdin.end(i.fields.getTextInputValue('body'));
    }
    const {stdout} = await command;
    const result = JSON.parse(stdout.trim().split('\n').at(-1));
    if (result.status === 'unlinked') {
      await i.editReply({content:'Sign in with Discord on the game website, or link Discord from your existing game account. ' + config.gameUrl, embeds:[], components:[], allowedMentions:{parse:[]}});
    } else if (result.status === 'characters') {
      const selection = roster(result.characters, rosterPage ? Number(i.customId.slice(6)) : 0, config.gameUrl);
      if (result.slept) selection.content = result.sleepNotice || 'Your character is asleep.';
      await i.editReply(selection);
    } else if (result.status === 'unavailable') {
      await i.editReply({content:'That character is unavailable. Run /lots to choose one of your characters.', embeds:[], components:[]});
    } else if (result.status === 'mailbox') {
      await i.editReply(mailboxView(result, characterId));
    } else if (result.status === 'mail-message') {
      await i.editReply(mailMessageView(result, characterId));
    } else if (result.status === 'presence') {
      await i.editReply(presenceView(result, characterId));
    } else if (result.status === 'player-profile') {
      await i.editReply(publicRecordView(result, characterId, config.gameUrl));
    } else if (result.status === 'board') {
      await i.editReply(boardView(result, characterId));
    } else if (result.status === 'stage') {
      await i.editReply(view(result, key?.startsWith('p') ? Number(key.slice(1)) : 0, characterId, config.gameUrl));
    } else {
      throw new Error('Unexpected game response');
    }
  } catch (error) {
    console.error('Stage request failed', error.name, error.code ?? '');
    if (i.deferred) await reportMoveFailure(i, start);
  } finally { busy.delete(discordId); }
}
client.on(Events.InteractionCreate, i => handle(i).catch(() => console.error('Discord interaction expired')));
client.login(token).catch(() => {console.error('Discord login failed. Check the bot token.');process.exit(1);});
