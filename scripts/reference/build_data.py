#!/usr/bin/env python3
"""Membangun berkas data referensi modul Reference dari dataset sumber (lihat ADR-0004).

Dipakai pengembang saat memperbarui snapshot; TIDAK dijalankan saat runtime aplikasi.
Pemakaian:
  python -I scripts/reference/build_data.py --wilayah <wilayah.sql> --iso <folder iso> --out app/Modules/Reference/Resources/data

Folder --iso harus berisi: country-codes.csv, currency-codes.csv, language-codes.csv,
country-id.json, currency-id.json, language-id.json, zone.tab, iso3166.tab.
Semua berkas sumber diperlakukan sebagai data tak tepercaya: hanya dibaca sebagai teks/CSV/JSON.
"""
import argparse
import csv
import gzip
import hashlib
import io
import json
import re
import sys
from pathlib import Path

RETRIEVED = '2026-11-17'


def sha256(p: Path) -> str:
    return hashlib.sha256(p.read_bytes()).hexdigest()


def build_regions(src: Path, out: Path) -> dict:
    text = src.read_text(encoding='utf-8')
    rows = [(c, n.replace("''", "'")) for c, n in re.findall(r"\('([0-9.]+)','((?:[^']|'')*)'\)", text)]
    codes = {c for c, _ in rows}
    assert len(codes) == len(rows), 'kode ganda'
    pat = re.compile(r'\d{2}(\.\d{2}(\.\d{2}(\.\d{4})?)?)?')
    for c, n in rows:
        assert pat.fullmatch(c), c
        assert 1 <= len(n) <= 100, (c, n)
        assert '.' not in c or c.rsplit('.', 1)[0] in codes, 'yatim: ' + c
    rows.sort(key=lambda r: [int(x) for x in r[0].split('.')])
    buf = io.StringIO()
    w = csv.writer(buf, lineterminator='\n')
    w.writerows(rows)
    with open(out / 'regions.csv.gz', 'wb') as fh:
        with gzip.GzipFile(filename='', mode='wb', fileobj=fh, mtime=0) as gz:
            gz.write(buf.getvalue().encode('utf-8'))
    lv = {1: 0, 2: 0, 3: 0, 4: 0}
    for c, _ in rows:
        lv[c.count('.') + 1] += 1
    return {'rows': len(rows), 'levels': lv}


FUND = {'BOV', 'CHE', 'CHW', 'CLF', 'COU', 'MXV', 'USN', 'UYI', 'UYW'}
METAL = {'XAU', 'XAG', 'XPD', 'XPT'}
SPECIAL = {'XBA', 'XBB', 'XBC', 'XBD', 'XDR', 'XSU', 'XTS', 'XUA', 'XXX', 'XAD'}


def build_sets(iso: Path, out: Path) -> dict:
    stats = {}
    # --- negara (ISO 3166-1) ---
    cc = list(csv.DictReader((iso / 'country-codes.csv').open(encoding='utf-8')))
    name_id = json.loads((iso / 'country-id.json').read_text(encoding='utf-8'))
    tab = {}
    for l in (iso / 'iso3166.tab').read_text(encoding='utf-8').splitlines():
        if l and not l.startswith('#'):
            p = l.split('\t')
            tab[p[0]] = p[1]
    countries = []
    for r in cc:
        a2 = r['ISO3166-1-Alpha-2'].strip()
        if not a2:
            continue
        cur = r['ISO4217-currency_alphabetic_code'].strip().split(',')[0].strip() or None
        countries.append({
            'alpha2': a2,
            'alpha3': r['ISO3166-1-Alpha-3'].strip(),
            'numeric': r['ISO3166-1-numeric'].strip().zfill(3),
            'name_id': name_id[a2],
            'name_en': (r['CLDR display name'] or tab[a2]).strip(),
            'dial_code': r['Dial'].strip() or None,
            'currency_code': cur,
        })
    assert len(countries) == 249 and set(tab) == {c['alpha2'] for c in countries}
    countries.sort(key=lambda c: c['name_id'].lower())
    (out / 'countries.json').write_text(json.dumps(countries, ensure_ascii=False, indent=0), encoding='utf-8')
    stats['countries'] = len(countries)

    # --- mata uang (ISO 4217, hanya yang masih berlaku) ---
    cid = json.loads((iso / 'currency-id.json').read_text(encoding='utf-8'))
    seen = {}
    for r in csv.DictReader((iso / 'currency-codes.csv').open(encoding='utf-8')):
        code = r['AlphabeticCode'].strip()
        if not code or r['WithdrawalDate'].strip():
            continue
        mu = r['MinorUnit'].strip()
        item = {
            'code': code,
            'numeric': r['NumericCode'].strip().zfill(3),
            'minor_unit': int(mu) if mu.isdigit() else None,
            'name_en': r['Currency'].strip(),
            'name_id': cid.get(code) or r['Currency'].strip(),
        }
        if code in FUND:
            item['kind'] = 'fund'
        elif code in METAL:
            item['kind'] = 'metal'
        elif code in SPECIAL:
            item['kind'] = 'special'
        else:
            item['kind'] = 'currency'
        if code in seen:
            assert seen[code]['numeric'] == item['numeric'] and seen[code]['name_en'] == item['name_en'], code
        seen[code] = item
    cur = sorted(seen.values(), key=lambda c: c['code'])
    assert 'IDR' in seen and seen['IDR']['minor_unit'] == 2 and seen['IDR']['numeric'] == '360'
    (out / 'currencies.json').write_text(json.dumps(cur, ensure_ascii=False, indent=0), encoding='utf-8')
    stats['currencies'] = len(cur)

    # --- bahasa (ISO 639-1) ---
    lid = json.loads((iso / 'language-id.json').read_text(encoding='utf-8'))
    langs = [
        {
            'alpha2': r['alpha2'],
            'name_en': r['English'].strip(),
            'name_id': lid.get(r['alpha2']) or r['English'].strip(),
            'is_supported': r['alpha2'] in ('id', 'en'),
        }
        for r in csv.DictReader((iso / 'language-codes.csv').open(encoding='utf-8'))
    ]
    assert len(langs) == 183 and {l['alpha2'] for l in langs} >= {'id', 'en'}
    (out / 'languages.json').write_text(json.dumps(langs, ensure_ascii=False, indent=0), encoding='utf-8')
    stats['languages'] = len(langs)

    # --- zona waktu (IANA zone.tab) ---
    abbr = {'Asia/Jakarta': 'WIB', 'Asia/Pontianak': 'WIB', 'Asia/Makassar': 'WITA', 'Asia/Jayapura': 'WIT'}
    zones = [{'identifier': 'UTC', 'country_alpha2': None, 'comment': 'Waktu universal terkoordinasi', 'abbreviation': None}]
    for l in (iso / 'zone.tab').read_text(encoding='utf-8').splitlines():
        if not l or l.startswith('#'):
            continue
        p = l.split('\t')
        zones.append({
            'identifier': p[2],
            'country_alpha2': p[0],
            'comment': p[3] if len(p) > 3 else None,
            'abbreviation': abbr.get(p[2]),
        })
    ids = [z['identifier'] for z in zones]
    assert len(ids) == len(set(ids))
    assert {c for c in (z['country_alpha2'] for z in zones) if c} <= {c['alpha2'] for c in countries}
    (out / 'timezones.json').write_text(json.dumps(zones, ensure_ascii=False, indent=0), encoding='utf-8')
    stats['timezones'] = len(zones)
    return stats


def main() -> None:
    ap = argparse.ArgumentParser()
    ap.add_argument('--wilayah', required=True, type=Path)
    ap.add_argument('--iso', required=True, type=Path)
    ap.add_argument('--out', required=True, type=Path)
    a = ap.parse_args()
    a.out.mkdir(parents=True, exist_ok=True)
    regions = build_regions(a.wilayah, a.out)
    sets = build_sets(a.iso, a.out)
    names = ['country-codes.csv', 'currency-codes.csv', 'language-codes.csv', 'country-id.json',
             'currency-id.json', 'language-id.json', 'zone.tab', 'iso3166.tab']
    src = {k: sha256(a.iso / k) for k in names}
    src['wilayah.sql'] = sha256(a.wilayah)
    (a.out / 'source-hashes.json').write_text(
        json.dumps({'retrieved': RETRIEVED, 'regions': regions, 'sets': sets, 'sha256': src}, indent=1), encoding='utf-8')
    print(json.dumps({'regions': regions, 'sets': sets}))


if __name__ == '__main__':
    sys.exit(main())
