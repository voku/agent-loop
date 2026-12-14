import json,sys,os,glob,re,csv
import os; here=os.environ['V207_DIR']
cases={c['id']:c for c in json.load(open(here+'/frozen-cases.json'))['cases']}
rows=[]
for d in sorted(glob.glob(here+'/runs/*')):
    rj=json.load(open(d+'/run.json')) if os.path.exists(d+'/run.json') else None
    if not rj: continue
    res=None;model=None;tools=[];bash=[]
    for l in open(d+'/stream.jsonl'):
        try: e=json.loads(l)
        except: continue
        if e.get('type')=='system' and e.get('subtype')=='init': model=e.get('model')
        if e.get('type')=='assistant':
            for c in e['message'].get('content',[]):
                if c.get('type')=='tool_use':
                    tools.append(c['name'])
                    if c['name']=='Bash': bash.append(c['input'].get('command',''))
        if e.get('type')=='result': res=e
    text=(res or {}).get('result') or ''
    m=re.findall(r'\{\s*"sites"\s*:\s*\[.*?\]\s*\}',text,re.S)
    sites=[]
    if m:
        try: sites=json.loads(m[-1])['sites']
        except Exception: pass
    exp=cases[rj['case']]['expected_sites']
    hit=set();extra=0;seen=set()
    for s in sites:
        f=str(s.get('file','')).lstrip('./'); l=int(s.get('line',0) or 0)
        if (f,l) in seen: continue
        seen.add((f,l))
        idx=[i for i,e in enumerate(exp) if e['file']==f and e['line_start']<=l<=e['line_end']]
        if idx: hit.add(idx[0])
        else: extra+=1
    reported=len(seen)
    u=(res or {}).get('usage',{})
    rows.append(dict(arm=rj['arm'],case=rj['case'],rep=rj['rep'],model=model,expected=len(exp),reported=reported,hits=len(hit),missed=len(exp)-len(hit),extras=extra,
        precision=round(len(hit)/reported,3) if reported else 0, recall=round(len(hit)/len(exp),3),
        input_tokens=u.get('input_tokens',0)+u.get('cache_read_input_tokens',0)+u.get('cache_creation_input_tokens',0),
        output_tokens=u.get('output_tokens',0),cost_usd=(res or {}).get('total_cost_usd'),turns=(res or {}).get('num_turns'),wall_s=rj['wall_s'],
        tool_calls=len(tools),agent_map_calls=sum('agent-map' in b for b in bash),parsed=bool(m),exit=rj['exit']))
w=csv.DictWriter(open(here+'/results.csv','w',newline=''),fieldnames=list(rows[0].keys()) if rows else ['none'])
w.writeheader(); [w.writerow(r) for r in rows]
for r in rows: print(r)
print('total cost',round(sum((r['cost_usd'] or 0) for r in rows),2))
