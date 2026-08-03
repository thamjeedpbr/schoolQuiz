# Seed data

Two CSVs read by `GeographySeeder` and `SchoolSeeder`. They are checked in on
purpose: a fresh clone should be able to `migrate:fresh --seed` and find every real
school in Kerala, without a network call or a spreadsheet nobody can find.

| File | Rows | Read by |
|---|---|---|
| `kerala-sub-districts.csv` | 163 | `GeographySeeder` |
| `kerala-schools.csv` | 12,760 | `SchoolSeeder` |

## Where it comes from

KITE's **Sametham** directory, General Education Department, Government of Kerala
(`https://sametham.kite.kerala.gov.in`). Downloaded 3 August 2026, from two
different views of the same data:

- **The 14 district pages** (`search/districtWiseSchools/{1..14}`) list every
  school with its finance type, the classes it teaches, its local body,
  constituencies and map coordinates — but not a usable sub-district: the "Block
  Name" column is the rural development block, which is empty for any school
  inside a town.
- **The educational hierarchy** (`publicView/districts` →
  `publicView/eduDistricts` → `publicView/subDistricts`) is walked in
  `scripts/crawl.py` to get the real sub-district: the AEO (Assistant Educational
  Officer) office a school is actually administered under. This is the unit
  Sametham itself uses to list a school, both rural and urban, so it is what
  `sub_districts` holds — 163 of them, not an invented block/municipality split.

`scripts/build-kerala-data.py` joins the two: everything about a school from the
district pages, placed into its real sub-district from the crawl.

## What the columns became

The code prefix (`LP:`, `UP:`, `HS:`) becomes `category`, except that `HS` with
classes running to 12 is an `HSS`. Finance type maps to `management` (Aided →
`aided`, Government → `govt`, Unaided Recognised → `unaided`). "Level Name"
(`1 - 4`, `5 - 12`) becomes `class_from` / `class_to` — the classes the school
actually teaches, which `category` only approximates: two schools both filed as
HSS can run 1-12 and 8-12. The local body name becomes `place`; its kind
(Panchayat / Municipality / Corporation) becomes `local_body_type`. The map link
on each row becomes `latitude` / `longitude`, cut to seven decimal places.

Names are kept verbatim apart from title-casing words that are SHOUTED — tokens of
four letters or fewer are left alone, because those are initialisms (`GHSS`,
`NSS`). Sub-district codes are positional (`TVM-01`, `TVM-02`), assigned
alphabetically within a district — no two Sametham sub-district names collide
within one, so this needed no disambiguation.

`name_ml` is null throughout, for schools and sub-districts alike: Sametham
publishes both in English only, and an invented transliteration would be worse
than none.

## Rebuilding it

```bash
for i in $(seq 1 14); do
  curl -sL "https://sametham.kite.kerala.gov.in/search/districtWiseSchools/$i" -o "d$i.html"
done
python3 scripts/crawl.py               # writes edu-subdistricts.json (not checked in)
python3 scripts/build-kerala-data.py   # reads both, writes the two CSVs
```

`crawl.py` makes several hundred requests (14 districts × 3 levels for the
education-district lookup, then one page per sub-district × level) and takes a few
minutes; it retries transient failures but prints anything it could not fetch.

**Sub-district codes will shift if the source adds or renames a unit** — schools
are attached to sub-districts by id, and the seeder matches on code. Diff a
rebuild against the checked-in file before trusting it, don't just overwrite.

`tests/Unit/SeedDataTest.php` checks both CSVs hold together before any of this
reaches a database. Two rows are known, pinned exceptions rather than bugs: school
`28209` has no local body in the source, and school `39548` is filed under
Pathanamthitta on the revenue-district page but Sasthamcotta (Kollam) on its AEO
page - Sametham's own two views disagree, not a parsing mistake here.
