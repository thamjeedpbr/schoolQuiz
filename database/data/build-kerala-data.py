"""
Turns the 14 saved Sametham district pages into the two CSVs the seeders read.

Source: https://sametham.kite.kerala.gov.in/search/districtWiseSchools/{1..14}
(KITE, General Education Department, Government of Kerala). Page N is the Nth
revenue district in the same order the app lists them, TVM -> KSD.
"""
import csv, json, re, html, collections, sys

DISTRICTS = ['TVM','KLM','PTA','ALP','KTM','IDK','EKM','TSR','PKD','MLP','KKD','WYD','KNR','KSD']
ROW = re.compile(r'<tr>\s*<td\s*>(\d+)</td>(.*?)</tr>', re.S)
CELL = re.compile(r'<td[^>]*>(.*?)</td>', re.S)
# The source spells a handful of places two ways; one row must not become two units.
CANON = {'Thrikkakkara': 'Thrikkakara', 'Angamali': 'Angamaly', 'Chalakkudy': 'Chalakudy'}
MANAGEMENT = {'Aided': 'aided', 'Government': 'govt', 'Unaided Recognised': 'unaided'}
LABEL = {'block': 'Block', 'municipality': 'Municipality', 'corporation': 'Corporation'}


def clean(cell: str) -> str:
    cell = re.sub(r'<[^>]+>', ' ', cell)
    return re.sub(r'\s+', ' ', html.unescape(cell)).strip()


def tidy(name: str) -> str:
    """SHOUTED words become Title Case; short all-caps tokens are initialisms (GHSS, NSS)."""
    return ' '.join(t.title() if t.isalpha() and t.isupper() and len(t) > 4 else t
                    for t in name.split(' '))


def local_body(cell: str):
    m = re.match(r'^(.*?)\s*\(([A-Z])\)$', cell)
    if not m:
        return None, None
    name = tidy(m.group(1).strip())
    return CANON.get(name, name), m.group(2)


def parse():
    rows = []
    for i, code in enumerate(DISTRICTS, start=1):
        page = open(f'd{i}.html', encoding='utf-8').read()
        for m in ROW.finditer(page):
            c = [clean(x) for x in CELL.findall(m.group(2))]
            if len(c) < 9:
                continue
            prefix, school_code = re.match(r'(?:([A-Z]+):\s*)?(\S+)', c[0]).groups()
            place, kind = local_body(c[3])
            rows.append({
                'district': code,
                'code': school_code,
                'name': tidy(c[1]),
                'block': tidy(c[2]),
                'place': place or (tidy(c[3]) or None),
                'urban': kind if kind in ('M', 'C') else None,
                'category': prefix,
                'level_to': int(re.split(r'\s*-\s*', c[7])[1]),
                'management': MANAGEMENT[c[6]],
                'phone': c[8] or None,
            })
    return rows


def sub_districts(rows):
    """
    A district is covered by its development blocks (rural) plus its municipalities
    and corporations (urban) - Sametham leaves the block column empty for a school
    inside an urban body, which is how the two halves are told apart.
    """
    seen = collections.OrderedDict()
    for r in rows:
        if r['block']:
            key = (r['district'], 'block', r['block'])
        elif r['urban']:
            key = (r['district'], 'corporation' if r['urban'] == 'C' else 'municipality', r['place'])
        else:
            continue
        seen[key] = seen.get(key, 0) + 1

    # A place that appears as both municipality and corporation is one place whose
    # status changed; the corporation is the current one.
    superseded = {(d, 'municipality', n) for (d, k, n) in seen if k == 'corporation'}
    fold = {k: (k[0], 'corporation', k[2]) for k in seen if k in superseded}
    for k in fold:
        del seen[k]

    kinds = collections.defaultdict(set)
    for d, kind, name in seen:
        kinds[(d, name)].add(kind)

    counter = collections.Counter()
    units = {}
    for (d, kind, name) in sorted(seen, key=lambda k: (DISTRICTS.index(k[0]), k[2], k[1])):
        letter = 'B' if kind == 'block' else 'U'
        counter[(d, letter)] += 1
        # Kottayam the block and Kottayam the municipality are different places.
        label = f'{name} ({LABEL[kind]})' if len(kinds[(d, name)]) > 1 else name
        units[(d, kind, name)] = {
            'district_code': d,
            'code': f'{d}-{letter}{counter[(d, letter)]:02d}',
            'name': label,
            'type': kind,
        }
    for src, dst in fold.items():
        units[src] = units[dst]
    return units


def main():
    rows = parse()
    units = sub_districts(rows)

    ordered = sorted({id(u): u for u in units.values()}.values(),
                     key=lambda u: (DISTRICTS.index(u['district_code']), u['code']))
    with open('kerala-sub-districts.csv', 'w', newline='\n', encoding='utf-8') as fh:
        w = csv.DictWriter(fh, ['district_code', 'code', 'name', 'type'])
        w.writeheader()
        w.writerows(ordered)

    with open('kerala-schools.csv', 'w', newline='\n', encoding='utf-8') as fh:
        w = csv.writer(fh)
        w.writerow(['code', 'name', 'district_code', 'sub_district_code', 'place', 'category', 'management', 'phone'])
        for r in sorted(rows, key=lambda r: (DISTRICTS.index(r['district']), r['code'])):
            if r['block']:
                unit = units[(r['district'], 'block', r['block'])]
            elif r['urban']:
                kind = 'corporation' if r['urban'] == 'C' else 'municipality'
                unit = units[(r['district'], kind, r['place'])]
            else:
                unit = None
            # HS covers 5-10; the same code with a 12 on the end is higher secondary.
            category = r['category'] if r['category'] != 'HS' else ('HSS' if r['level_to'] >= 11 else 'HS')
            w.writerow([r['code'], r['name'], r['district'], unit['code'] if unit else '',
                        r['place'] or '', category, r['management'], r['phone'] or ''])

    print(f'{len(ordered)} sub-districts, {len(rows)} schools')


main()
