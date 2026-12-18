from pathlib import Path
import csv,json,collections
P=Path(__file__).parent
prices=[48,225,585,990,1575,2250,2790,3420,4230,5040,5850,6840,8010,9000,10350]
def dump(name,data): (P/name).write_text(json.dumps(data,ensure_ascii=False,indent=2)+'\n')
def tsv(name,rows):
    with (P/name).open('w',encoding='utf-8',newline='') as f:
        w=csv.DictWriter(f,fieldnames=list(rows[0]),delimiter='\t',lineterminator='\n');w.writeheader();w.writerows(rows)
lines=(P/'campaign_source.txt').read_text().splitlines(); campaigns=[];items=[];titles=[{'victories':0,'title':'Intern'}]
for i in range(32):
    n=i+1;name,boss,tactic,intro,win,pre,post=lines[i*3].split('|'); assert pre==titles[-1]['title'],(n,pre)
    campaign={'id':f'campaign-{n:02}','number':n,'minimum_victories':i,'name':name,'description':intro,'final_opponent':boss,'signature_tactic':tactic,'boss_intro':f'The final challenge of {name} awaits. Your opponent is {boss}, relying on {tactic}. Your entire campaign comes down to this.','victory_text':win,'defeat_text':'The final challenge has gone against you. Your campaign is not over forever, but today your political credibility has run out.','title_after_victory':post,'equipment_set':i,'phase':'municipal' if n<=6 else 'provincial' if n<=14 else 'federal' if n<=23 else 'national_challenges'}
    campaigns.append(campaign);titles.append({'victories':n,'title':post})
    for kind,raw in [('offensive',lines[i*3+1]),('defensive',lines[i*3+2])]:
        names=raw.split(';');assert len(names)==15,(n,kind,len(names));assert len(set(names))==15,(n,kind)
        for strength,(item,price) in enumerate(zip(names,prices),1):items.append({'id':f'{n:02}-{kind[0]}-{strength:02}','campaign_number':n,'minimum_victories':i,'type':kind,'name':item,'strength':strength,'price':price})
dump('campaigns.json',campaigns);tsv('equipment.tsv',items);tsv('titles.tsv',titles)
stats=[(36,14,10,1,1),(97,24,21,3,3),(148,34,32,5,4),(162,45,43,7,6),(198,55,53,9,7),(234,66,64,11,8),(268,77,74,13,10),(302,89,84,15,11),(336,101,94,17,13),(369,114,105,19,14),(402,127,115,21,15),(435,141,125,23,17),(467,156,135,25,18),(499,172,145,27,20),(531,189,155,29,21),(563,207,166,31,22),(36,0,1,0,0),(0,0,1,0,25)]
counts=[20,22,23,22,26,22,25,24,23,13,12,12,12,11,13,6,1,1];grave=[2,6,2,7,5,4,5,6,4,2,2,2,3,2,1,2,0,0];counter=collections.Counter();opponents=[]
losses=['Your response never quite reaches the point. The news cycle moves on without you.','The opposing argument lands. Your campaign runs out of credibility.','You retreat to the campaign office to reconsider the strategy.','The exchange goes against you. Your team starts drafting a statement.','Your last rebuttal fails to change the result. Today belongs to your opponent.']
def opponent(level,name,tactic,win,theme,unlock,idx):
    money,xp,hp,atk,defence=stats[level-1]; return {'id':f'{"unlock" if unlock else "opponent"}-{idx:03}','name':name,'level':level,'signature_tactic':tactic,'victory_text':win,'defeat_text':losses[(idx-1)%len(losses)],'money':money,'experience':xp,'credibility':hp,'attack':atk,'defence':defence,'forest':1,'graveyard':0,'minimum_victories':max(0,unlock-1),'campaign_unlock':unlock or '', 'theme':{'C':'Canadian politics','S':'Strategists universe','A':'Alberta'}[theme]}
for raw in (P/'opponents_source.txt').read_text().splitlines():
    if raw.startswith('#'):continue
    l,n,t,w,theme=raw.split('|');l=int(l);counter[l]+=1;r=opponent(l,n,t,w,theme,0,len(opponents)+1);r['graveyard']=int(counter[l]>counts[l-1]-grave[l-1]);opponents.append(r)
assert [counter[i] for i in range(1,19)]==counts
for raw in (P/'unlocks_source.txt').read_text().splitlines():
    c,l,n,t,w=raw.split('|');c,l=int(c),int(l);r=opponent(l,n,t,w,'A' if c in [4,6,8,9,10,14,19] else 'S' if c==32 else 'C',c,c);opponents.append(r)
assert len({r['name'] for r in opponents})==len(opponents)
tsv('opponents.tsv',opponents)
events=[]
for line in (P/'events_source.txt').read_text().splitlines():
    key,title,intro,a,ae,ar,b,be,br=line.split('|');choices=[]
    for i,(label,effect,result) in enumerate([(a,ae,ar),(b,be,br)]):
        choices.append({'id':str(i+1),'label':label,'effects':{k:int(v) for k,v in (x.split(':') for x in effect.split(','))},'result':result})
    events.append({'id':key,'title':title,'description':intro,'minimum_victories':0,'choices':choices})
dump('events.json',events)
mentors=[('Volunteer Captain','Canvass Script'),('School Council Veteran','Meeting Procedure'),('Riding Organizer','Membership Plan'),('Constituency Assistant','Casework File'),('Field Director','Volunteer Schedule'),('Communications Advisor','Talking Points'),('Policy Advisor','Briefing Note'),('Campaign Manager','Target Seat Strategy'),('Senior Press Secretary','Media Rebuttal'),('Legislative Strategist','Standing Orders'),('National Field Director','Voter Contact Model'),('Chief of Staff','Caucus Coordination'),('Veteran Campaign Strategist','Campaign Playbook'),('The Strategists Training Panel','Collective Strategic Analysis')]
ms=[]
for i,(n,t) in enumerate(mentors,1):ms.append({'id':f'mentor-{i:02}','name':n,'level':i,'signature_tactic':t,'credibility':12 if i==1 else 22 if i==2 else i*11,'attack':i*2,'defence':i*2,'victory_text':f'You have passed the {n} challenge. Your political experience has translated into real skill.','defeat_text':f'The {n} has exposed a gap in your preparation. Gain more experience and try again.'})
tsv('mentors.tsv',ms)
parties=[('liberal','Liberal','#D71920','Fundraising is a political skill in its own right.','goldFactor',1.2),('conservative','Conservative','#1856A0','A sharp argument can set the agenda.','attack',1),('ndp','NDP','#F58220','Grassroots work means there is always one more door to knock on.','turns',1),('bloc','Bloc Québécois','#42A4DC','A clear political identity is a formidable defence.','defense',1),('green','Green','#3D9B35','Political survival requires resilience.','health',2)]
dump('parties.json',[{'id':i,'name':n,'colour':c,'description':d,'configuration':{k:v}} for i,n,c,d,k,v in parties])
print('campaigns',len(campaigns),'equipment',len(items),'titles',len(titles),'opponents',len(opponents),'events',len(events),'mentors',len(ms))
