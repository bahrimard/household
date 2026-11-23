import json, re, csv, sys, collections
base = sys.argv[1]
def n(s):
    s = re.sub("['`’]", "", s.upper()); s = re.sub(r"[^A-Z0-9 ]", " ", s)
    return re.sub(r"\s+", " ", s).strip()
def kabn(s):
    u = n(s); typ = "KOTA" if u.startswith("KOTA") else "KAB"
    u = re.sub(r"^(KABUPATEN|KAB|KOTA)\b", "", u).strip()
    u = re.sub(r"\b(ADMINISTRASI|ADM)\b", "", u)
    u = re.sub(r"\bKEP\b", "KEPULAUAN", u)
    return typ + ":" + re.sub(r"\s+", " ", u).strip()
ref = []
for line in open(f"{base}/ref.txt", encoding="utf-8"):
    c, kel, kec, kab, prov = line.rstrip("\n").split("|")
    ref.append((c, n(prov), kabn(kab), n(kec), n(kel)))
pos = json.load(open(f"{base}/pos.json", encoding="utf-8"))
P = [(pc, n(prov), kabn(kab), n(kec), n(kel), (kel, kec, kab, prov)) for pc, kel, kec, kab, prov in pos]
def index(items, key):
    d = collections.defaultdict(list)
    for it in items: d[key(it)].append(it)
    return d
tiers = [("exact", lambda x: (x[1], x[2], x[3], x[4])), ("tanpa-kecamatan", lambda x: (x[1], x[2], x[4])), ("tanpa-kabupaten", lambda x: (x[1], x[3], x[4]))]
res = {}; used_pos = set(); stat = collections.Counter()
remaining = ref
for name, kf in tiers:
    pi = index([p for p in P if id(p) not in used_pos], kf); ri = index(remaining, kf)
    nxt = []
    for r in remaining:
        k = kf(r); ps = pi.get(k, []); rs = ri[k]
        if len(ps) == 1 and len(rs) == 1:
            res[r[0]] = ps[0][0]; used_pos.add(id(ps[0])); stat[name] += 1
        else: nxt.append(r)
    remaining = nxt
with open(f"{base}/kodepos-pos.csv", "w", newline="", encoding="utf-8") as f:
    w = csv.writer(f); w.writerow(["kode", "kodepos"])
    for k in sorted(res): w.writerow([k, res[k]])
unm_pos = [p for p in P if id(p) not in used_pos]
with open(f"{base}/unmatched-ref.txt", "w", encoding="utf-8") as f:
    f.write("\n".join(r[0] for r in remaining))
with open(f"{base}/unmatched-pos.txt", "w", encoding="utf-8") as f:
    f.write("\n".join(" | ".join(p[5]) + " | " + p[0] for p in unm_pos))
old = {}
for row in csv.DictReader(open(f"{base}/../kodepos-out/kodepos.csv", encoding="utf-8")): old[row["kode"]] = row["kodepos"]
same = sum(1 for k, v in res.items() if old.get(k) == v)
print(dict(stat), "dicocokkan:", len(res), "dari ref:", len(ref), "ref tak cocok:", len(remaining), "pos tak terpakai:", len(unm_pos))
print("sama dengan cahyadsn:", same, f"({same/len(res):.1%})", "beda:", len(res) - same)

# --- tahap fuzzy konservatif (ejaan berbeda) ---
import difflib
def ratio(a, b): return difflib.SequenceMatcher(None, a, b).ratio()
fz = collections.Counter()
free_pos = [p for p in P if id(p) not in used_pos]
by_kec = collections.defaultdict(list)
for p in free_pos: by_kec[(p[1], p[2], p[3])].append(p)
by_kab = collections.defaultdict(list)
for p in free_pos: by_kab[(p[1], p[2])].append(p)
still = []
for r in remaining:
    best = None
    for tier, pool, thr in (("fuzzy-kecamatan", by_kec.get((r[1], r[2], r[3]), []), 0.82),):
        cands = [(ratio(r[4], p[4]), p) for p in pool if id(p) not in used_pos]
        cands.sort(key=lambda t: -t[0])
        if cands and cands[0][0] >= thr and (len(cands) == 1 or cands[0][0] - cands[1][0] >= 0.08):
            best = (tier, cands[0][1])
    if not best:
        pool = [p for p in by_kab.get((r[1], r[2]), []) if id(p) not in used_pos]
        cands = [((ratio(r[4], p[4]) + ratio(r[3], p[3])) / 2, p) for p in pool if ratio(r[3], p[3]) >= 0.8]
        cands.sort(key=lambda t: -t[0])
        if cands and cands[0][0] >= 0.88 and (len(cands) == 1 or cands[0][0] - cands[1][0] >= 0.06):
            best = ("fuzzy-kabupaten", cands[0][1])
    if best:
        res[r[0]] = best[1][0]; used_pos.add(id(best[1])); fz[best[0]] += 1
    else: still.append(r)
remaining = still
with open(f"{base}/kodepos-pos.csv", "w", newline="", encoding="utf-8") as f:
    w = csv.writer(f); w.writerow(["kode", "kodepos"])
    for k in sorted(res): w.writerow([k, res[k]])
open(f"{base}/unmatched-ref.txt", "w", encoding="utf-8").write("\n".join(r[0] for r in remaining))
unm_pos = [p for p in P if id(p) not in used_pos]
open(f"{base}/unmatched-pos.txt", "w", encoding="utf-8").write("\n".join(" | ".join(p[5]) + " | " + p[0] for p in unm_pos))
same = sum(1 for k, v in res.items() if old.get(k) == v)
print("FUZZY", dict(fz), "total dicocokkan:", len(res), "ref tak cocok:", len(remaining), "pos tak terpakai:", len(unm_pos))
print("sama dengan cahyadsn:", same, f"({same/len(res):.1%})")
