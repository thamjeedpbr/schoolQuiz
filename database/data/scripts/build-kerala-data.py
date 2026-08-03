"""
Turns two Sametham crawls into the CSVs the seeders read.

Source: KITE's Sametham directory, General Education Department, Government of
Kerala (https://sametham.kite.kerala.gov.in). Two separate crawls, because the
detail a school needs lives on its district page and its sub-district only shows
up by walking district -> education district -> sub-district -> school:

  for i in $(seq 1 14); do
    curl -sL "https://sametham.kite.kerala.gov.in/search/districtWiseSchools/$i" -o "d$i.html"
  done
  python3 crawl.py    # writes edu-subdistricts.json

Then this script. See README.md for what each column became and why.
"""
import csv, json, re, html, collections, sys

DISTRICTS = ['TVM','KLM','PTA','ALP','KTM','IDK','EKM','TSR','PKD','MLP','KKD','WYD','KNR','KSD']
ROW = re.compile(r'<tr>\s*<td\s*>(\d+)</td>(.*?)</tr>', re.S)
CELL = re.compile(r'<td[^>]*>(.*?)</td>', re.S)
CANON = {'Thrikkakkara': 'Thrikkakara', 'Angamali': 'Angamaly', 'Chalakkudy': 'Chalakudy'}
MANAGEMENT = {'Aided': 'aided', 'Government': 'govt', 'Unaided Recognised': 'unaided'}
BODY = {'P': 'panchayat', 'M': 'municipality', 'C': 'corporation'}
# The maps link on each row is the only place the school's position appears.
COORDS = re.compile(r'maps\?q=(-?[\d.]+),(-?[\d.]+)')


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


def parse_schools():
    """The 14 district pages: everything about a school except which sub-district it is in."""
    rows = []
    for i, code in enumerate(DISTRICTS, start=1):
        page = open(f'd{i}.html', encoding='utf-8').read()
        for m in ROW.finditer(page):
            c = [clean(x) for x in CELL.findall(m.group(2))]
            if len(c) < 9:
                continue
            prefix, school_code = re.match(r'(?:([A-Z]+):\s*)?(\S+)', c[0]).groups()
            place, kind = local_body(c[3])
            level_from, level_to = (int(x) for x in re.split(r'\s*-\s*', c[7]))
            at = COORDS.search(m.group(2))
            rows.append({
                'district': code,
                'code': school_code,
                'name': tidy(c[1]),
                'place': place or (tidy(c[3]) or None),
                'local_body_type': BODY.get(kind),
                # A trailing asterisk footnotes a constituency spanning two districts.
                'parliament': tidy(c[4].rstrip(' *')) or None,
                'assembly': tidy(c[5]) or None,
                'category': prefix,
                'level_from': level_from,
                'level_to': level_to,
                'management': MANAGEMENT[c[6]],
                'phone': c[8] or None,
                # The source prints these as raw floats - 8.6322500000000009 - so
                # cut them to the seven decimal places the column stores.
                'latitude': f'{float(at.group(1)):.7f}' if at else None,
                'longitude': f'{float(at.group(2)):.7f}' if at else None,
            })
    return rows


def sub_district_units(raw_subs):
    """
    Assign each real Sametham sub-district (an AEO office - Assistant Educational
    Officer - the unit a school is actually administered under) a stable code.

    Positional and alphabetical within a district: `TVM-01`, `TVM-02`. No two
    Sametham sub-district names collide within a district, so unlike the block /
    municipality split this needed once considering, this needs no disambiguation.
    """
    by_district = collections.defaultdict(list)
    for sid, row in raw_subs.items():
        by_district[row['district']].append((sid, row['name']))

    units = {}
    for d in DISTRICTS:
        for i, (sid, name) in enumerate(sorted(by_district.get(d, []), key=lambda x: x[1]), start=1):
            units[sid] = {'district_code': d, 'code': f'{d}-{i:02d}', 'name': name}
    return units


def main():
    rows = parse_schools()

    crawl = json.load(open('edu-subdistricts.json', encoding='utf-8'))
    units = sub_district_units(crawl['sub_districts'])
    school_to_sub = crawl['schools']   # school code -> sametham sub-district id

    ordered = sorted(units.values(), key=lambda u: (DISTRICTS.index(u['district_code']), u['code']))
    with open('kerala-sub-districts.csv', 'w', newline='\n', encoding='utf-8') as fh:
        w = csv.DictWriter(fh, ['district_code', 'code', 'name'])
        w.writeheader()
        w.writerows(ordered)

    unplaced = 0
    with open('kerala-schools.csv', 'w', newline='\n', encoding='utf-8') as fh:
        w = csv.writer(fh)
        w.writerow(['code', 'name', 'district_code', 'sub_district_code', 'place',
                    'local_body_type', 'assembly_constituency', 'parliament_constituency',
                    'category', 'management', 'class_from', 'class_to', 'phone',
                    'latitude', 'longitude'])
        for r in sorted(rows, key=lambda r: (DISTRICTS.index(r['district']), r['code'])):
            sid = school_to_sub.get(r['code'])
            unit = units.get(sid)
            if unit is None:
                unplaced += 1
            # HS covers 5-10; the same code with a 12 on the end is higher secondary.
            category = r['category'] if r['category'] != 'HS' else ('HSS' if r['level_to'] >= 11 else 'HS')
            w.writerow([r['code'], r['name'], r['district'], unit['code'] if unit else '',
                        r['place'] or '', r['local_body_type'] or '',
                        r['assembly'] or '', r['parliament'] or '',
                        category, r['management'], r['level_from'], r['level_to'],
                        r['phone'] or '', r['latitude'] or '', r['longitude'] or ''])

    print(f'{len(ordered)} sub-districts, {len(rows)} schools, {unplaced} unplaced', file=sys.stderr)


main()
