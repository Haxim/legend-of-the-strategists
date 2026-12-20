# Legend of the Strategists — implementation-ready content pack

Use this pack alongside the earlier implementation brief. It supplies actual names, numerical data and narrative text. Do not spend another model pass brainstorming replacements for the supplied content. All content is original satirical game writing, not statements of fact about real people. Fictional situations with real names are explicitly fictional. The Carter line and the Chester–Annalise goddaughter relationship supplied by the project owner are the intended podcast quotation and lore references; do not add invented podcast quotations.

## Files and integration

- `campaigns.json`: 32 ordered campaigns, bosses, tactics, opening and victory narrative, campaign IDs and equipment indexes. Campaign 1 requires zero previous victories. Campaign 32 requires 31. After 32, retain the final equipment set and permit repeating the final campaign; continue incrementing victories and awarding classic permanent benefits. Use the highest available title.
- `equipment.tsv`: 960 items (480 offensive / 480 defensive), 15 each per campaign. Strength and price match NB-Core's progression. Item IDs are stable; same strength and price across sets. Select the greatest available minimum_victories not exceeding the current victory count. Names recurring in different campaigns are deliberate.
- `opponents.tsv`: 288 shared opponents matching NB-Core's seed distribution by level, plus 32 additional campaign-unlocked encounters. Use shared pool plus opponents with minimum_victories <= current wins. The campaign-unlock column identifies the initial unlock, not exclusive availability. Opponents at level 17 and 18 mirror the unusual original seed rows; do not expose them to ordinary low-level encounters. Forest/graveyard counts per level match NB-Core; placement on specific new names is a thematic choice. No PHP AI script is embedded in the content. The NB-Core special-script creature needs separate mechanical adaptation if supported safely; do not execute legacy scripts. Base level stats for that row are retained.
- `mentors.tsv`: 14 mentor challenges, matching upstream progression stats; verify NB-Core master seed before importing and adjust numeric values if required, without changing names or narrative.
- `titles.tsv`: 33 titles including zero victories and the 32nd victory.
- `parties.json`: five party alignments and existing race configuration keys. Party affiliation is personal, not the municipal candidate's formal party label.
- `specialties.json`: 3 specialties, 12 skills, with upstream identifiers and themed strings. Preserve upstream buff identifiers and numeric mechanics; adapt message keys and template variables to the actual existing buff schema. Not every generic message key applies to every buff.
- `world.json`: terminology, locations, actions, battle copy and recurring NPC roles. The hub is the Public Square rather than a literal legislature so that the municipal campaigns make sense. The location keys after the current upstream scenes describe intended additions, not evidence they already exist.
- `events.json`: 28 fully written two-choice events. Effects use money, xp, hp (credibility), turns. Values are proposed content balancing, NOT verified NB-Core event formulae. Clamp healing to max, never permit negative balances or turns; disable unaffordable actions with clear text. Prefer existing event/turn cost handling and avoid charging twice. Scale or revise rewards if testing shows imbalance. Preserve the existing overall special-event chance and use safe structured effects, not arbitrary scripts.

## Chester’s and professional networking

Chester runs the bar, provisionally named **Chester’s**. His goddaughter Annalise Klingbeil runs Crisis Management, and Leah Ward helps players decide their next move from a booth at Chester’s. The relationship is grounded in the episode description supplied by the project owner; all in-game dialogue is fictional.

Disable romance entirely in both web and Discord, including any classic Violet/Seth interactions that are ported. Replace them with professional introductions, strategy conversations and rapport. Retain applicable NB-Core mechanical limits, costs, checks and benefits, after auditing the actual inn mechanics. Do not implement marriage, flirting, kissing, sexual rewards, jealousy or gender restrictions. The supplied `world.json` hospitality definition contains dialogue and action labels. Do not invent a parallel relationship simulator; if classic charm is retained, expose it as Professional Rapport. Existing romance state must not surface in the UI. Chester and Annalise also appear in `events.json`.

## Implementation requirements

Working fork: https://github.com/Haxim/legend-of-the-strategists

Gameplay reference: https://github.com/NB-Core/lotgd (master)

Technical upstream: https://github.com/lotgd/lotgd (main)

Inspect NB-Core's installer, weapon/armour shops, dragon reset and scaling, forest encounters, new-day handling, training, titles, banking and trade-in formulas. Restore classic mechanics rather than inventing new ones. The confirmed equipment seed has 195 items per shop across 13 sets; this content extends it to 32 sets. The NB-Core boss has base level 17, 300 health, 45 attack, 25 defence at max level 15, before its scaling based on dragon-kill modifiers. Verify the full formula and permanent upgrade mechanics directly. Multiple-opponent fights default to unlocking after ten victories; verify configuration and implementation. Keep 15 levels per campaign.

Maintain the existing Symfony entities and handlers where practical. Import the pack using stable IDs, migrations or idempotent data commands. Do not reload fixtures destructively or overwrite existing accounts, characters, Discord links, gameplay state or historical progression. Preserve canonical internal identifiers where needed. Apply identical player-facing content and state across web and Discord. Preserve classic keyboard shortcuts, light/dark mode and button-based Discord navigation. Keep multiple characters per account. Do not modify production DB during development. Avoid overlapping branches.

Canadian English throughout. School councils / parent councils, ridings, caucuses, nomination races and confidence votes; avoid US political terminology. National campaign milestones are deliberately fictional and linear; the player is a strategist rather than the holder of every office. Some campaigns are political challenges rather than elections, hence Campaign Victories.

Every encounter opponent and final boss must be an identifiable person or political role: politician, operative, journalist, public servant, advocate, consultant, voter or institutional representative. No abstract podcast jokes, objects, panels or personified concepts as opponents. The shared roster contains Canadian political archetypes, with Alberta as a smaller component; the unlock roster adds named historical and contemporary political figures. The Strategists, Balance of Power, Chester, Annalise and their extended universe are allies only, never hostile encounters or campaign bosses. Keep their humour in dialogue, shops, mentoring, equipment and events. Avoid presenting game outcomes as real incidents. Do not imply a real individual committed misconduct.

## Acceptance checks

- Exactly 32 campaigns; 33 career titles; 960 equipment rows; 288 shared opponents plus 32 unlocked opponents; 14 mentors; 5 parties; 3 specialties / 12 skills; 28 events.
- Verify no allied NPC or abstract podcast reference appears as an opponent or boss. Verify the bar is run by Chester, Annalise is his goddaughter, and all hospitality interactions are non-romantic and gender-neutral in both clients.
- Check every campaign has exactly 15 items of each type and all strength values 1–15.
- Check all IDs and level/count distributions. Ensure campaign victory 1 unlocks campaign 2 and its equipment, and the final campaign remains repeatable.
- Verify base stats and classic mechanics with source and tests. Content is ready to import but the actual game integration and balance testing have not been performed.
- Retheme remaining hardcoded battle messages, navigation and error text in both clients using the supplied terminology. Do not leave fantasy terminology visible or introduce a new election simulator.

Source references checked: https://github.com/NB-Core/lotgd/blob/master/install/data/installer_sqlstatements.php ; https://github.com/NB-Core/lotgd/blob/master/weapons.php ; https://github.com/NB-Core/lotgd/blob/master/armor.php ; https://github.com/NB-Core/lotgd/blob/master/dragon.php ; https://github.com/NB-Core/lotgd/blob/master/src/Lotgd/Forest.php ; https://github.com/lotgd/lotgd/blob/main/src/DataFixtures/SpecialtyFixtures.php .
