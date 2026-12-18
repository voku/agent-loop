#!/usr/bin/env python3
"""Learning-retrieval lab (#457, GH-457-G): compare ways to find past learnings for a planned change.

Dev-only. Decides nothing and writes no learning artifact. Reads, at a Git ref:
  - the committed learning corpus (.agent-loop/learning: findings, notes, proposals), each unit in the
    version it was first committed (later edits such as archive reasons are not visible to queries);
  - the Git history (co-change, citations, file existence);
  - agent-map PHP relations, rebuilt per query at the last commit before the query time (cached).

Ground truths, never produced by the lab:
  B1 pattern recurrence: a proposal groups findings of different tasks under one pattern_key. For a
     later task's finding, the earlier findings (and notes made from them) of the group are relevant.
     Query input: that finding's scope (the planned files of its task) only.
  B2 explicit citation: a commit cites an existing finding/note/proposal id. Query input: the commit's
     changed files (known only after the fact; reported separately). The commit subject is never used.
Corpora: 'raw' = findings + notes (what could be offered); 'curated' = published notes only (what
agent-recall-compiler's LearningNoteRecallProvider serves today, with its own matching as the baseline;
other Recall channels are not modelled).
Probabilistic similarity (LSA) is a ranking signal only, never evidence or authority.
"""
import argparse, collections, glob, hashlib, json, math, os, random, re, shutil, subprocess, sys, tempfile, time
sys.dont_write_bytecode = True

ap = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
ap.add_argument('--repo', default='.', help='repository with .agent-loop/learning committed at --ref')
ap.add_argument('--ref', default='origin/main')
ap.add_argument('--cache', default=None, help='cache dir for per-query agent-map snapshots (default: build/learning-retrieval-cache)')
ap.add_argument('--agent-loop', default=None, help='agent-loop executable used for map build (default: <repo>/bin/agent-loop)')
ap.add_argument('--map-paths', default='src,tests')
ap.add_argument('--holdout', type=float, default=0.4, help='newest share of queries kept for holdout')
ap.add_argument('--availability', choices=('ref', 'created'), default='ref',
                help="when a unit counts as available: 'ref' = once committed on --ref (an agent working on the ref); "
                     "'created' = its created_at (a workspace that already holds it locally)")
ap.add_argument('--json', action='store_true')
ap.add_argument('--issue-pattern', default=r'GH-(\d+)',
                help='regex whose first group (or whole match) is the issue a task id belongs to; units of another task of the '
                     'same issue are relevant as same-issue carry-over (B3), not as cross-task recurrence')
ap.add_argument('--no-snapshots', action='store_true', help='use the current .agent-loop/map instead of per-query snapshots (leaks future code)')
args = ap.parse_args()
REPO = os.path.abspath(args.repo)
CACHE = os.path.abspath(args.cache or os.path.join(REPO, 'build', 'learning-retrieval-cache'))
AGENT_LOOP = args.agent_loop or os.path.join(REPO, 'bin', 'agent-loop')
os.makedirs(CACHE, exist_ok=True)

def git(*a, check=True):
    return subprocess.run(['git', '-C', REPO, *a], capture_output=True, text=True, check=check).stdout

def ts(s):
    from datetime import datetime
    return datetime.fromisoformat(s.replace('Z', '+00:00')).timestamp()

# ------------------------------------------------------------------ Git history
COMMITS = []
cur = None
for line in git('log', args.ref, '--no-merges', '--name-only', '--format=@@%H|%at|%s').splitlines():
    if line.startswith('@@'):
        h, at, subj = line[2:].split('|', 2)
        cur = dict(h=h, t=int(at), subj=subj, files=[]); COMMITS.append(cur)
    elif line.strip() and cur:
        cur['files'].append(line.strip())
COMMITS.sort(key=lambda c: c['t'])
CODE = re.compile(r'^(src|tests|bin|resources|tools|docs)/')
LEARN = '.agent-loop/learning/'

def first_version(path):
    """The unit as first committed (following renames: archive/consolidate moves) and that commit's time."""
    log = git('log', args.ref, '--follow', '--name-status', '--format=@@%H|%at', '--', path)
    entries = []
    for block in log.split('@@')[1:]:
        head, _, rest = block.partition('\n')
        h, at = head.split('|')
        names = [l.split('\t')[-1] for l in rest.splitlines() if l.strip()]
        if names:
            entries.append((h, int(at), names[-1]))
    if not entries:
        return None, None
    h, at, old_path = entries[-1]
    try:
        return json.loads(git('show', f'{h}:{old_path}')), at
    except (subprocess.CalledProcessError, json.JSONDecodeError):
        return None, None

# ------------------------------------------------------------------ corpus (first committed versions)
CREATED_FALLBACK = 0
def avail(j, first_at):
    global CREATED_FALLBACK
    if not j.get('created_at'):
        # Also under --availability=created: a unit without created_at falls back to its first commit; counted.
        CREATED_FALLBACK += 1
        return first_at
    created = ts(j['created_at'])
    return max(created, first_at) if args.availability == 'ref' else created

def norm(p):
    p = re.sub(r'^repo:[^:]+:', '', p.strip())
    while p.startswith('./'):
        p = p[2:]
    return p.rstrip('/')

UNITS, PROPOSALS = {}, {}
paths = git('ls-tree', '-r', '--name-only', args.ref, LEARN).split()
for p in paths:
    if not p.endswith('.json'):
        continue
    kind = p[len(LEARN):].split('/')[0]
    if kind not in ('findings', 'notes', 'proposals'):
        continue
    j, first_at = first_version(p)
    if not isinstance(j, dict) or 'id' not in j:
        continue
    if kind == 'proposals':
        cur_j = json.loads(git('show', f'{args.ref}:{p}'))
        PROPOSALS[j['id']] = cur_j      # grouping is the retrospective ground truth, read at --ref
        continue
    if kind == 'findings':
        if j.get('status') == 'candidate':
            continue
        text = ' '.join(str(j.get(k) or '') for k in ('observation', 'hypothesis', 'validated_conclusion'))
        ev = [norm(e['path']) for e in j.get('evidence', []) if e.get('type') == 'file_reference' and e.get('path')]
        UNITS[j['id']] = dict(id=j['id'], kind='finding', task=j.get('task_id'), t=avail(j, first_at),
                              scope=[norm(s) for s in j.get('scope', []) if s], ev=ev, text=text, tags=[])
    else:
        c = j.get('content')
        text = c if isinstance(c, str) else json.dumps(c, ensure_ascii=False)
        UNITS[j['id']] = dict(id=j['id'], kind='note', task=None, t=avail(j, first_at), scope=[norm(s) for s in j.get('scope', [])],
                              ev=[], text=text, tags=[t.lower() for t in j.get('tags', [])], src=j.get('source_findings', []),
                              status=j.get('status', 'active'))

STOP = set('the a an and or of to in for on is are be was were it this that with as by from at not no into than then its their '
           'there which when where who what how has have had can will may should must only also both each per'.split())
def toks(s):
    s = re.sub(r'([a-z])([A-Z])', r'\1 \2', s)
    return [w for w in re.findall(r'[a-z0-9]{3,}', s.lower()) if w not in STOP]
for u in UNITS.values():
    u['tok'] = collections.Counter(toks(u['text']))
    u['len'] = len(u['text'])
    u['anch'] = set(u['scope']) | set(u['ev'])

# ------------------------------------------------------------------ queries
Q = []
ISSUE_RE = re.compile(args.issue_pattern)
def issue_key(m):
    return m.group(1) if ISSUE_RE.groups else m.group(0)
def issue_of(task):
    m = ISSUE_RE.match(task or '')
    return issue_key(m) if m else None
def issues_in(text):
    return {issue_key(m) for m in re.finditer(r'(?<![A-Za-z0-9])(?:' + args.issue_pattern + ')', text)}
note_of = collections.defaultdict(set)
for u in UNITS.values():
    for f in u.get('src', []):
        note_of[f].add(u['id'])
groups = collections.defaultdict(set)
for p in PROPOSALS.values():
    if p.get('status') == 'rejected':
        continue    # a rejected consolidation is no evidence that the findings share a lesson
    for f in p.get('source_findings', []):
        if f in UNITS:
            groups[p.get('pattern_key') or p['id']].add(f)
b1 = {}
for key, members in groups.items():
    ms = sorted((UNITS[m] for m in members), key=lambda u: (u['t'], u['id']))
    for i, u in enumerate(ms):
        earlier = [e for e in ms[:i] if e['task'] != u['task']]
        if not earlier or not u['scope']:
            continue
        issue = issue_of(u['task'])
        same = [e for e in earlier if issue is not None and issue_of(e['task']) == issue]
        for bench, part in (('B1', [e for e in earlier if e not in same]), ('B3', same)):
            if not part:
                continue
            rel = {e['id'] for e in part}
            for e in part:
                rel |= {n for n in note_of[e['id']] if UNITS[n]['t'] < u['t']}
            q = b1.setdefault((bench, u['id']), dict(id=bench + ':' + u['id'], bench=bench, t=u['t'], tasks={u['task']},
                                                     files=sorted(set(u['scope'])), rel=set()))
            q['rel'] |= rel
Q.extend(b1.values())
KNOWN_TASKS = {u['task'] for u in UNITS.values() if u.get('task')}
ID_RE = re.compile(r'(finding\.20\d\d-\d\d-\d\d\.[0-9a-f]+|learning-note\.20\d\d-\d\d-\d\d\.[0-9a-f]+|proposal\.20\d\d-\d\d-\d\d\.[0-9a-f]+)')
by_hash = {c['h']: c for c in COMMITS}
for block in git('log', args.ref, '--no-merges', '--format=@@%H|%at%n%B').split('@@')[1:]:
    head, _, body = block.partition('\n')
    h, at = head.split('|'); at = int(at)
    cited = set(ID_RE.findall(body))
    c = by_hash.get(h)
    if not cited or not c:
        continue
    files = sorted(f for f in c['files'] if CODE.match(f) and not f.startswith('docs/dogfood'))
    # The citing commit's own task(s): units of those tasks are neither candidates nor relevant.
    tasks = {t for t in KNOWN_TASKS if re.search(r'(?<![A-Za-z0-9-])' + re.escape(t) + r'(?![A-Za-z0-9])', body)}
    rel = set()
    for cid in cited:
        ids = [f for f in PROPOSALS.get(cid, {}).get('source_findings', [])] if cid.startswith('proposal.') else [cid]
        rel |= {i for i in ids if i in UNITS and UNITS[i]['t'] < at - 3600 and UNITS[i]['task'] not in tasks}
    if not files:
        continue
    # The commit's issues: those of its known tasks and of every task-like id its message names.
    issues = ({issue_of(t) for t in tasks} | issues_in(body)) - {None}
    same = {i for i in rel if issue_of(UNITS[i]['task']) in issues}
    base = git('rev-parse', '--verify', '--quiet', f'{h}^', check=False).strip() or None
    for bench, part in (('B2', rel - same), ('B3', same)):
        if part:
            Q.append(dict(id=bench + ':' + h[:10], bench=bench, t=at, tasks=tasks, files=files, rel=part, base=base))
Q.sort(key=lambda q: (q['t'], q['id']))
assert len({q['id'] for q in Q}) == len(Q), 'duplicate query ids'
if not Q:
    sys.exit(f'no queries: {len(UNITS)} learning units at {args.ref} and no proposal group or citation commit to measure against')
# The time split covers cross-task recurrence (B1, B2) only; same-issue carry-over (B3) is reported apart.
CROSS = [q for q in Q if q['bench'] != 'B3']
for i, q in enumerate(CROSS):
    q['split'] = 'dev' if i < int(len(CROSS) * (1 - args.holdout)) else 'holdout'
for q in Q:
    q.setdefault('split', None)
    if 'base' not in q:   # B1: the last commit on the ref before the finding existed
        q['base'] = next((c['h'] for c in reversed(COMMITS) if c['t'] < q['t']), None)

# ------------------------------------------------------------------ per-query code graph (agent-map snapshot)
KIND_W = dict(extends=1.0, implements=1.0, overrides=0.9, instantiates=0.8, calls=0.7, references_type=0.6, property_access=0.4)
GRAPHS = {}
def graph_at(commit):
    if args.no_snapshots:
        commit = 'current'
    if commit is None:   # no commit on --ref before the query (e.g. shallow history): no graph
        return {}
    if commit in GRAPHS:
        return GRAPHS[commit]
    paths_key = hashlib.sha256(args.map_paths.encode()).hexdigest()[:12]
    cached = os.path.join(CACHE, f'{commit}-{paths_key}.json')
    if commit == 'current':
        src = os.path.join(REPO, '.agent-loop/map/php-relations.json')
        if not os.path.exists(src):
            sys.exit(f'--no-snapshots needs a built agent-map index at {src}; run agent-loop map build first')
    elif os.path.exists(cached):
        src = cached
    else:
        wt = tempfile.mkdtemp(prefix='lr-snap-')
        try:
            subprocess.run(['git', '-C', REPO, 'worktree', 'add', '-q', '--detach', wt, commit], check=True, capture_output=True)
            os.symlink(os.path.join(REPO, 'vendor'), os.path.join(wt, 'vendor'))
            built = subprocess.run(['php', AGENT_LOOP, 'map', 'build', '--paths=' + args.map_paths], cwd=wt, capture_output=True, text=True)
            relations = os.path.join(wt, '.agent-loop/map/php-relations.json')
            if built.returncode != 0 or not os.path.exists(relations):
                detail = (built.stderr or built.stdout).strip().splitlines()[-1:] or ['no output']
                sys.exit(f'map build at {commit} failed (exit {built.returncode}, {relations} '
                         f"{'present' if os.path.exists(relations) else 'missing'}): {detail[0]}; "
                         'fix the snapshot build or rerun with --no-snapshots')
            shutil.copy(relations, cached)
        except subprocess.CalledProcessError as error:
            sys.exit(f'cannot create a snapshot worktree at {commit}: {(error.stderr or b"").decode(errors="replace").strip()}')
        finally:
            subprocess.run(['git', '-C', REPO, 'worktree', 'remove', '--force', wt], capture_output=True)
        src = cached
    rel = json.load(open(src))['relations']
    cls_file, meth = {}, {}
    for r in rel:
        if r['kind'] == 'defines':
            for t in r['target_ids']:
                cls_file[t.split(':', 1)[1]] = r['file']
    def sym_file(sid):
        kind, _, name = sid.partition(':')
        return cls_file.get(name.split('::')[0]) if kind in ('class', 'type', 'method', 'property') else None
    deps = collections.defaultdict(dict)
    for r in rel:
        if r['kind'] not in KIND_W:
            continue
        a = r['file']
        for t in r['target_ids']:
            b = sym_file(t)
            if b and b != a:
                for x, y in ((a, b), (b, a)):
                    w, k = deps[x].get(y, (0, r['kind']))
                    deps[x][y] = (w + 1, k if KIND_W[k] >= KIND_W[r['kind']] else r['kind'])
    GRAPHS[commit] = deps
    return deps

def neighbours(q, depth):
    deps = graph_at(q['base'])
    best = {f: (1.0, f) for f in q['files']}
    frontier = [(f, 1.0, f) for f in q['files']]
    for _ in range(depth):
        nxt = []
        for f, s, path in frontier:
            for g, (w, k) in deps.get(f, {}).items():
                ns = s * KIND_W[k] * min(1.0, 0.5 + math.log1p(w) / 6)
                if ns > best.get(g, (0, ''))[0]:
                    best[g] = (ns, f'{path} -{k}-> {g}')
                    nxt.append((g, ns, best[g][1]))
        frontier = nxt
    return best

# ------------------------------------------------------------------ per-query corpus statistics (no future knowledge)
def corpus(q, curated):
    out = []
    for u in UNITS.values():
        if u['t'] >= q['t'] or (u['task'] and u['task'] in q['tasks']):
            continue
        if curated and (u['kind'] != 'note' or u.get('status') not in (None, 'active')):
            continue
        out.append(u)
    return out

def bm25_index(units):
    df = collections.Counter()
    for u in units:
        df.update(set(u['tok']))
    n = len(units) or 1
    avg = sum(sum(u['tok'].values()) for u in units) / n or 1
    def score(qt, u, k1=1.2, b=0.75):
        L = sum(u['tok'].values()) or 1
        s = 0.0
        for w in set(qt):
            tf = u['tok'].get(w, 0)
            if tf:
                s += math.log(1 + (n - df[w] + 0.5) / (df[w] + 0.5)) * tf * (k1 + 1) / (tf + k1 * (1 - b + b * L / avg))
        return s
    return score

def file_terms(files):
    return toks(' '.join(re.sub(r'\.php$', '', os.path.basename(f)) for f in files))

def covers(scope, f):
    best = 0
    for s in scope:
        if s in ('*', '/', ''):
            best = max(best, 1)
        elif f == s:
            best = max(best, 10000 + len(s))
        elif f.startswith(s + '/'):
            best = max(best, len(s))
    return best

def cochange(q):
    qf = set(q['files']); cnt = collections.Counter(); base = collections.Counter()
    for c in COMMITS:
        if c['t'] >= q['t']:
            break
        fs = {f for f in c['files'] if CODE.match(f)}
        if not fs or len(fs) > 40:
            continue
        hit = len(fs & qf)
        for f in fs:
            base[f] += 1
            if hit and f not in qf:
                cnt[f] += hit
    return {f: v / math.sqrt(base[f]) for f, v in cnt.items()}

try:
    import numpy as np
    from sklearn.feature_extraction.text import TfidfVectorizer
    from sklearn.decomposition import TruncatedSVD
    HAVE_LSA = True
except Exception:
    HAVE_LSA = False

# ------------------------------------------------------------------ signals: unit -> (score, reason)
def signals(q, units):
    """All base signals for one query, computed once. Each maps unit id -> (score, reason)."""
    S = {}
    S['exact_scope'] = {}
    for u in units:
        if not u['scope'] or any(s in ('*', '/') for s in u['scope']):
            S['exact_scope'][u['id']] = (0.001, 'project-wide scope')
            continue
        best = max((covers(u['scope'], f), f) for f in q['files'])
        if best[0]:
            S['exact_scope'][u['id']] = (best[0], f'scope covers {best[1]}')
    for d in (1, 2):
        nb = neighbours(q, d)
        S[f'graph_d{d}'] = {}
        for u in units:
            hit = max(((nb[a][0], nb[a][1]) for a in u['anch'] if a in nb), default=None)
            if hit:
                S[f'graph_d{d}'][u['id']] = hit
    co = cochange(q); qf = set(q['files'])
    S['cochange'] = {}
    for u in units:
        v = max(((5.0 if a in qf else co.get(a, 0)), a) for a in u['anch']) if u['anch'] else (0, None)
        if v[0] > 0:
            S['cochange'][u['id']] = (v[0], f'co-changed with {v[1]}')
    score = bm25_index(units)
    qt = file_terms(q['files'])
    S['terms'] = {u['id']: (s, 'shares domain terms with planned files') for u in units if (s := score(qt, u)) > 0}
    nb2 = neighbours(q, 2)
    extra = [f for f, _ in sorted(nb2.items(), key=lambda x: -x[1][0]) if f not in q['files']][:15]
    qt2 = file_terms(extra)
    S['terms_graph'] = {}
    for u in units:
        s = score(qt, u) + 0.5 * score(qt2, u)
        if s > 0:
            S['terms_graph'][u['id']] = (s, 'domain terms of planned files and their graph neighbours')
    S['recency'] = {u['id']: (u['t'], 'recent') for u in units}
    if HAVE_LSA and len(units) >= 10:
        docs = [' '.join(toks(u['text'])) or 'empty' for u in units]
        vec = TfidfVectorizer(min_df=1, sublinear_tf=True); X = vec.fit_transform(docs)
        k = max(2, min(48, X.shape[1] - 1, len(units) - 1))
        svd = TruncatedSVD(n_components=k, random_state=7); E = svd.fit_transform(X)
        E /= np.linalg.norm(E, axis=1, keepdims=True) + 1e-9
        qv = svd.transform(vec.transform([' '.join(qt)]))[0]; qv /= np.linalg.norm(qv) + 1e-9
        sims = E @ qv
        S['lsa'] = {u['id']: (float(sims[i]), f'semantic similarity {sims[i]:.2f} (advisory)') for i, u in enumerate(units) if sims[i] > 0.1}
        S['_vectors'] = {u['id']: E[i] for i, u in enumerate(units)}
    return S

def ranked(sig):
    return sorted(((s, uid, why) for uid, (s, why) in sig.items()), key=lambda x: (-x[0], x[1]))

def rrf(S, names, k=60, weights=None):
    sc = collections.defaultdict(float); why = {}
    for n in names:
        if n not in S:
            continue
        for i, (s, uid, w) in enumerate(ranked(S[n])):
            sc[uid] += (weights or {}).get(n, 1.0) / (k + i + 1)
            why.setdefault(uid, f'{n}: {w}')
    return sorted(((v, uid, why[uid]) for uid, v in sc.items()), key=lambda x: (-x[0], x[1]))

def scope_first(S, then):
    first = ranked(S['exact_scope']); seen = {x[1] for x in first}
    return first + [x for x in ranked(S[then]) if x[1] not in seen]

def mmr(rank, S, lam=0.7, n=10):
    vec = S.get('_vectors')
    if not vec:
        return rank
    import numpy as np
    pool = rank[:30]; out = []
    top = max((x[0] for x in pool), default=1) or 1
    while pool and len(out) < n:
        def val(x):
            red = max((float(vec[x[1]] @ vec[y[1]]) for y in out), default=0.0)
            return lam * (x[0] / top) - (1 - lam) * red
        best = max(pool, key=val); pool.remove(best); out.append(best)
    return out + [x for x in rank if x not in out]

def adaptive(rank, frac=0.35):
    if not rank:
        return rank
    top = rank[0][0]
    return [x for x in rank if x[0] >= frac * top]

def learning_note_baseline(q, units):
    """agent-recall-compiler LearningNoteRecallProvider::match: notes only, scope prefix or tag overlap."""
    out = []
    for u in units:
        if u['kind'] != 'note':
            continue
        scope = u['scope']
        glob_ = not scope or any(s in ('*', '/') for s in scope)
        spec = max((covers(scope, f) for f in q['files']), default=0)
        if glob_ or spec:
            out.append((spec + (0 if not glob_ else 0.5), u['id'], 'project_wide_scope' if glob_ else 'scope_match'))
    return sorted(out, key=lambda x: (-x[0], x[1]))

STRATEGIES = {
    'baseline_random': lambda S, q, U: sorted(((random.Random(hashlib.sha256((q['id'] + u['id']).encode()).hexdigest()).random(), u['id'], 'random') for u in U), key=lambda x: -x[0]),
    'baseline_recent': lambda S, q, U: ranked(S['recency']),
    'baseline_learning_note_recall': lambda S, q, U: learning_note_baseline(q, U),
    'exact_scope': lambda S, q, U: ranked(S['exact_scope']),
    'graph_d1': lambda S, q, U: ranked(S['graph_d1']),
    'graph_d2': lambda S, q, U: ranked(S['graph_d2']),
    'cochange': lambda S, q, U: ranked(S['cochange']),
    'terms': lambda S, q, U: ranked(S['terms']),
    'terms_graph': lambda S, q, U: ranked(S['terms_graph']),
    'lsa': lambda S, q, U: ranked(S.get('lsa', {})),
    'scope_first_then_terms': lambda S, q, U: scope_first(S, 'terms'),
    'rrf_equal': lambda S, q, U: rrf(S, ['exact_scope', 'graph_d2', 'cochange', 'terms']),
    'rrf_equal_lsa': lambda S, q, U: rrf(S, ['exact_scope', 'graph_d2', 'cochange', 'terms', 'lsa']),
    'rrf_equal_lsa_recency': lambda S, q, U: rrf(S, ['exact_scope', 'graph_d2', 'cochange', 'terms', 'lsa', 'recency']),
    'rrf_lsa_mmr': lambda S, q, U: mmr(rrf(S, ['exact_scope', 'graph_d2', 'cochange', 'terms', 'lsa']), S),
    'rrf_lsa_adaptive': lambda S, q, U: adaptive(rrf(S, ['exact_scope', 'graph_d2', 'cochange', 'terms', 'lsa'])),
}

if not HAVE_LSA:
    STRATEGIES = {k: v for k, v in STRATEGIES.items() if 'lsa' not in k}

def metrics(rank, rel, budget_tokens=(1000, 2000)):
    ids = [x[1] for x in rank]
    out = {}
    for k in (5, 10):
        out[f'r{k}'] = len([i for i in ids[:k] if i in rel]) / len(rel)
    out['p5'] = len([i for i in ids[:5] if i in rel]) / 5
    out['fp5'] = len([i for i in ids[:5] if i not in rel])
    out['mrr'] = next((1 / (i + 1) for i, x in enumerate(ids) if x in rel), 0)
    dcg = sum(1 / math.log2(i + 2) for i, x in enumerate(ids[:10]) if x in rel)
    out['ndcg10'] = dcg / sum(1 / math.log2(i + 2) for i in range(min(10, len(rel))))
    out['tok5'] = sum(UNITS[i]['len'] for i in ids[:5]) / 4
    for b in budget_tokens:
        used, got = 0, 0
        for i in ids:
            c = UNITS[i]['len'] / 4
            if used + c > b:
                break
            used += c; got += i in rel
        out[f'r@{b}tok'] = got / len(rel)
    out['returned'] = len(ids)
    out['explained'] = sum(1 for x in rank[:5] if x[2]) / max(1, len(rank[:5]))
    return out

def run(curated):
    results = collections.defaultdict(lambda: collections.defaultdict(list)); per_q = collections.defaultdict(dict)
    timings = collections.defaultdict(float); hashes = collections.defaultdict(list)
    for qi, q in enumerate(Q):
        graph_at(q['base'])   # build or load the snapshot outside the timed part
        units = corpus(q, curated)
        rel = q['rel'] & {u['id'] for u in units}
        if curated:
            rel = {n for f in q['rel'] for n in note_of.get(f, ())} | {r for r in q['rel'] if r.startswith('learning-note')}
            rel &= {u['id'] for u in units}
        if not rel:
            continue
        t0 = time.perf_counter(); S = signals(q, units); tsig = time.perf_counter() - t0
        S2 = signals(q, units)   # a second, independent computation for the determinism check
        for name, fn in STRATEGIES.items():
            t1 = time.perf_counter(); r = fn(S, q, units); dt = time.perf_counter() - t1 + tsig
            r2 = fn(S2, q, units)
            hashes[name].append([x[1] for x in r] == [x[1] for x in r2])
            m = metrics(r, rel)
            if q['bench'] == 'B3':   # same-issue carry-over: never in all/dev/holdout, the paired statistics or timings
                keys = ('B3',)
            else:
                timings[name] += dt
                per_q[name][qi] = m
                keys = (q['split'], q['bench'], 'all')
            for split in keys:
                for k, v in m.items():
                    results[name][(split, k)].append(v)
    return results, per_q, timings, hashes

def table(results, split, cols):
    rows = []
    for name, d in results.items():
        vals = {c: (sum(d[(split, c)]) / len(d[(split, c)]) if d[(split, c)] else float('nan')) for c in cols}
        vals['n'] = len(d[(split, cols[0])])
        rows.append((name, vals))
    return rows

def bootstrap(per_q, name, metric='r5', n=2000):
    v = [m[metric] for m in per_q[name].values()]
    if not v:
        return (float('nan'),) * 3
    rng = random.Random(1); bs = sorted(sum(v[rng.randrange(len(v))] for _ in v) / len(v) for _ in range(n))
    return sum(v) / len(v), bs[int(0.025 * n)], bs[int(0.975 * n)]

report = dict(ref=args.ref, availability=args.availability, units=len(UNITS), queries=len(Q), b1=sum(q['bench'] == 'B1' for q in Q), b2=sum(q['bench'] == 'B2' for q in Q), b3=sum(q['bench'] == 'B3' for q in Q),
              dev=sum(q['split'] == 'dev' for q in Q), holdout=sum(q['split'] == 'holdout' for q in Q),
              lsa=HAVE_LSA, snapshots=not args.no_snapshots, corpora={},
              curated_notes=sum(1 for u in UNITS.values() if u['kind'] == 'note'),
              # Queries whose graph strategies ran on an empty code graph, and units without created_at.
              empty_graph_queries=sum(1 for q in Q if not graph_at(q['base'])),
              created_at_fallback_units=CREATED_FALLBACK)
cols = ['r5', 'r10', 'p5', 'fp5', 'mrr', 'ndcg10', 'r@1000tok', 'r@2000tok', 'tok5', 'returned', 'explained']
for corpus_name, curated in (('raw', False), ('curated', True)):
    results, per_q, timings, hashes = run(curated)
    c = report['corpora'][corpus_name] = {}
    for split in ('all', 'dev', 'holdout', 'B1', 'B2', 'B3'):
        c[split] = {name: vals for name, vals in table(results, split, cols)}
    c['ci_r5'] = {name: bootstrap(per_q, name) for name in per_q}
    c['ms_per_query'] = {name: round(timings[name] / max(1, len(per_q[name])) * 1000, 1) for name in per_q}
    c['deterministic'] = {name: all(v) for name, v in hashes.items() if v}
    c['paired_vs_exact_scope'] = {name: dict(
        wins=sum(per_q[name][k]['r5'] > per_q['exact_scope'][k]['r5'] for k in per_q[name]),
        losses=sum(per_q[name][k]['r5'] < per_q['exact_scope'][k]['r5'] for k in per_q[name])) for name in per_q}

if args.json:
    print(json.dumps(report, indent=1, default=str))
    sys.exit(0)
print(f"ref={args.ref} availability={args.availability} units={report['units']} queries={report['queries']} (B1 {report['b1']}, B2 {report['b2']}, same-issue B3 {report['b3']}; "
      f"dev {report['dev']}, holdout {report['holdout']}) lsa={'on' if HAVE_LSA else 'off (numpy/scikit-learn missing)'} "
      f"snapshots={'per query' if report['snapshots'] else 'OFF (current map: leaks future code)'} "
      f"empty_graph_queries={report['empty_graph_queries']} created_at_fallback_units={report['created_at_fallback_units']}")
for corpus_name, c in report['corpora'].items():
    if not c['all']:
        print(f"\n== corpus={corpus_name}: no query had a relevant unit in this corpus at its query time "
              f"(published notes: {report['curated_notes']}); every strategy delivers nothing relevant ==")
        continue
    for split in ('all', 'holdout', 'B1', 'B2', 'B3'):
        rows = c[split]
        n = max((v['n'] for v in rows.values()), default=0)
        print(f"\n== corpus={corpus_name} split={split} (queries with a relevant unit: {n}) ==")
        print(f"{'strategy':28}" + ''.join(f'{x:>10}' for x in cols))
        for name, v in rows.items():
            print(f'{name:28}' + ''.join(f'{v[x]:>10.3f}' if isinstance(v[x], float) else f'{v[x]:>10}' for x in cols))
    print(f'\n-- corpus={corpus_name}: R@5 bootstrap 95% CI, paired vs exact_scope, ms/query, deterministic --')
    for name, (m, lo, hi) in c['ci_r5'].items():
        pv = c['paired_vs_exact_scope'][name]
        print(f"{name:28} mean={m:.3f} CI=[{lo:.3f},{hi:.3f}] wins={pv['wins']} losses={pv['losses']} "
              f"ms={c['ms_per_query'][name]} det={c['deterministic'].get(name, 'n/a')}")
