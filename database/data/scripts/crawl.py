"""Walk Sametham's district -> education district -> sub-district -> school chain."""
import json, re, html, sys
from concurrent.futures import ThreadPoolExecutor
from urllib.request import urlopen, Request

BASE = 'https://sametham.kite.kerala.gov.in'
LEVELS = ['LP', 'UP', 'HS']
DISTRICTS = ['TVM','KLM','PTA','ALP','KTM','IDK','EKM','TSR','PKD','MLP','KKD','WYD','KNR','KSD']


def get(url, tries=3):
    for n in range(tries):
        try:
            req = Request(url, headers={'User-Agent': 'Mozilla/5.0'})
            return urlopen(req, timeout=90).read().decode('utf-8', 'replace')
        except Exception as e:
            if n == tries - 1:
                print('FAIL', url, e, file=sys.stderr)
                return ''


def links(page, kind):
    return re.findall(rf'href="{BASE}/publicView/{kind}/[A-Z]+/(\d+)"[^>]*>(.*?)</a>', page, re.S)


def main():
    pool = ThreadPoolExecutor(max_workers=8)

    # district -> education district ids
    jobs = {(lv, d): pool.submit(get, f'{BASE}/publicView/districts/{lv}/{d}')
            for lv in LEVELS for d in range(1, 15)}
    edu = {}                                  # (level, edu id) -> district code
    for (lv, d), f in jobs.items():
        for eid, _ in links(f.result(), 'eduDistricts'):
            edu[(lv, eid)] = DISTRICTS[d - 1]
    print(len(edu), 'education districts', file=sys.stderr)

    # education district -> sub-districts
    jobs = {k: pool.submit(get, f'{BASE}/publicView/eduDistricts/{k[0]}/{k[1]}') for k in edu}
    subs = {}                                 # sub id -> {district, name}
    for (lv, eid), f in jobs.items():
        for sid, name in links(f.result(), 'subDistricts'):
            name = re.sub(r'\s+', ' ', html.unescape(re.sub(r'<[^>]+>', '', name))).strip()
            prev = subs.get(sid)
            if prev and (prev['district'] != edu[(lv, eid)] or prev['name'] != name):
                print('CONFLICT', sid, prev, edu[(lv, eid)], name, file=sys.stderr)
            subs[sid] = {'district': edu[(lv, eid)], 'name': name}
    print(len(subs), 'sub-districts', file=sys.stderr)

    # sub-district -> school codes
    jobs = {(lv, sid): pool.submit(get, f'{BASE}/publicView/subDistricts/{lv}/{sid}')
            for lv in LEVELS for sid in subs}
    schools = {}
    for (lv, sid), f in jobs.items():
        for code in re.findall(rf'href="{BASE}/(\d+)"', f.result()):
            schools[code] = sid
    print(len(schools), 'schools placed', file=sys.stderr)

    json.dump({'sub_districts': subs, 'schools': schools}, open('edu-subdistricts.json', 'w'))


main()
