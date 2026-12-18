import {Client, Events, GatewayIntentBits, MessageFlags} from 'discord.js';
import {execFile} from 'node:child_process';
import {promisify} from 'node:util';
import {view, allowed} from './view.mjs';

const config = {guild:process.env.LOTS_GUILD, user:process.env.LOTS_USER, character:process.env.LOTS_CHARACTER};
const token = process.env.LOTS_BOT_TOKEN;
delete process.env.LOTS_BOT_TOKEN;
if (!token || ![config.guild,config.user].every(x => /^\d{17,20}$/.test(x)) ||
    !/^[1-9]\d{0,8}$/.test(config.character)) throw Error('Check LOTS environment settings');
const execute = promisify(execFile);
const client = new Client({intents:[GatewayIntentBits.Guilds]});
client.once(Events.ClientReady, async () => {
  try {
    const guild = await client.guilds.fetch(config.guild);
    await guild.commands.create({name:'lots',description:'Resume Legend of the Strategists privately'});
    console.log('Ready for /lots in the configured server');
  } catch { console.error('Check the guild ID and app installation'); process.exit(1); }
});

let busy = false;
async function handle(i) {
  const start = i.isChatInputCommand() && i.commandName === 'lots';
  const click = i.isButton() && /^lots:([a-f0-9]{32}|p\d{1,5})$/.test(i.customId);
  if (!start && !click) return;
  const reply = content => i.reply({content,flags:MessageFlags.Ephemeral});
  if (!allowed(i,config)) return reply('This pilot is private.');
  if (busy) return reply('One move is still processing. Refresh shortly.');
  busy = true;
  try {
    if (start) await i.deferReply({flags:MessageFlags.Ephemeral});
    else await i.deferUpdate();
    const key = start ? 'p0' : i.customId.slice(5);
    const paging = key.startsWith('p');
    const args = ['bin/console','lots:discord','--no-interaction','--no-ansi',config.character];
    if (!paging) args.push(key);
    const {stdout} = await execute('php',args,{timeout:45000,maxBuffer:2097152});
    const stage = JSON.parse(stdout.trim().split('\n').at(-1));
    await i.editReply(view(stage, paging ? Number(key.slice(1)) : 0));
  } catch (error) {
    console.error('Stage request failed', error.name, error.code ?? '');
    if (i.deferred) await i.editReply({content:'Unable to refresh. Use /lots to check your position before retrying.',embeds:[],components:[]});
  } finally { busy=false; }
}
client.on(Events.InteractionCreate, i => handle(i).catch(() => console.error('Discord interaction expired')));
client.login(token).catch(() => {console.error('Discord login failed. Check the bot token.');process.exit(1);});
