# Seed data

Two CSVs read by `GeographySeeder` and `SchoolSeeder`. They are checked in on
purpose: a fresh clone should be able to `migrate:fresh --seed` and find every real
school in Kerala, without a network call or a spreadsheet nobody can find.

| File | Rows | Read by |
|---|---|---|
| `kerala-sub-districts.csv` | 248 | `GeographySeeder` |
| `kerala-schools.csv` | 12,760 | `SchoolSeeder` |

## Where it comes from

KITE's **Sametham** directory, General Education Department, Government of Kerala:

```
https://sametham.kite.kerala.gov.in/search/districtWiseSchools/{1..14}
```

Page *N* is the *N*th revenue district in the same order the app lists them,
Thiruvananthapuram → Kasaragod. Downloaded 3 August 2026.

## What the columns became

**Sub-districts.** Sametham gives each school a *block*, and leaves that column
empty for a school inside a municipality or a corporation — blocks only cover the
countryside. Taking the block where there is one and the urban local body where
there is not partitions each district exactly once, which is what a ranking scope
needs. That yields 154 blocks, 88 municipalities and 6 corporations.

Where one name is used twice in a district it carries its kind, because Kottayam
the block and Kottayam the municipality really are different places. Where a name
appears as *both* a municipality and a corporation it is one place whose status
changed, and the corporation wins.

**Schools.** The code prefix (`LP:`, `UP:`, `HS:`) becomes `category`, except that
`HS` with classes running to 12 is an `HSS`. Finance type maps to `management`
(Aided → `aided`, Government → `govt`, Unaided Recognised → `unaided`). The local
body becomes `place`. Names are kept verbatim apart from title-casing words that
are SHOUTED — tokens of four letters or fewer are left alone, because those are
initialisms (`GHSS`, `NSS`).

Two schools have neither a block nor a local body in the source and so have no
sub-district. `name_ml` is null throughout: Sametham publishes names in English
only, and an invented transliteration would be worse than none.

## Rebuilding it

`build-kerala-data.py` regenerates both CSVs from the 14 saved pages:

```bash
for i in $(seq 1 14); do curl -sL "https://sametham.kite.kerala.gov.in/search/districtWiseSchools/$i" -o d$i.html; done
python3 build-kerala-data.py
```

Sub-district codes are positional (`TVM-B01`, `TVM-U01`), assigned alphabetically
within a district. **They will shift if the source adds a unit**, so a rebuild
must be checked against the existing file rather than trusted — students are
attached to sub-districts by id, and the seeder matches on code.

`tests/Unit/SeedDataTest.php` checks both files hold together before any of this
reaches a database.
