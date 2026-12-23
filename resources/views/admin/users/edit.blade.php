@extends('admin.layout')

@section('title', 'Edit '.$student->name)
@section('heading', 'Edit '.$student->name)
@section('subheading', 'What sign-up collected. Points, answers and streaks come from what the child actually did and cannot be edited.')

@php
    $account = $student->account;
    $mayEditAccount = ! $account->hasAnyRole(['super_admin', 'admin', 'content_editor']);
    $card = 'bg-white border border-slate-200 rounded shadow-sm p-5 space-y-4';
    $select = 'mt-1 block w-full rounded border px-3 py-2 text-sm shadow-sm focus:outline-none focus:ring-2 focus:ring-slate-400';
    $district = (string) old('district_id', $student->district_id);
    $subDistrict = (string) old('sub_district_id', $student->sub_district_id);
    $school = (string) old('school_id', $student->school_id);
@endphp

@section('actions')
    <a href="{{ route('admin.users.show', $student) }}" class="text-sm text-slate-600 underline">Back to {{ $student->name }}</a>
@endsection

@section('content')
    <form method="POST" action="{{ route('admin.users.update', $student) }}" class="max-w-3xl space-y-5" autocomplete="off">
        @csrf
        @method('PUT')

        <section class="{{ $card }}">
            <h2 class="font-medium text-slate-900">Student</h2>
            <div class="grid gap-4 sm:grid-cols-2">
                <x-admin.field name="name" label="Student name" required :value="$student->name" />
                <x-admin.field name="gender" label="Gender" type="select" :options="['male' => 'Boy', 'female' => 'Girl']" :value="$student->gender" />
                <x-admin.field name="dob" label="Date of birth" type="date" :value="$student->dob?->format('Y-m-d')" />
                <x-admin.field name="medium_preference" label="Medium" type="select" required :options="$media" :value="$student->medium_preference->value" />
            </div>
        </section>

        <section class="{{ $card }}">
            <h2 class="font-medium text-slate-900">Exam and class</h2>
            <div class="grid gap-4 sm:grid-cols-2">
                <x-admin.field name="exam_category_id" label="Exam category" type="select" :options="$categories"
                               :value="$student->exam_category_locked ? $student->exam_category_id : null"
                               placeholder="Automatic (follows the class)" />
                <x-admin.field name="grade_id" label="Class" type="select" :options="$grades" :value="$student->grade_id" />
            </div>
            <p class="text-xs text-slate-500">
                Points, level and streak belong to an exam category. Moving a child puts the current ones aside and brings
                back what they had in the new category, or starts afresh. A category they have never been in also starts its free trial.
            </p>
        </section>

        <section class="{{ $card }}">
            <h2 class="font-medium text-slate-900">School</h2>
            <p class="text-xs text-slate-500">
                District, then sub district, then school. Points already earned stay on the old school's boards; new answers count for the new one.
            </p>
            <div class="grid gap-4 sm:grid-cols-2">
                <div>
                    <label for="district_id" class="block text-sm font-medium text-slate-700">District</label>
                    <select id="district_id" name="district_id" class="{{ $select }} border-slate-300">
                        <option value="">— none —</option>
                        @foreach ($districts as $id => $name)
                            <option value="{{ $id }}" @selected($district === (string) $id)>{{ $name }}</option>
                        @endforeach
                    </select>
                    @error('district_id')<p class="mt-1 text-xs text-rose-600">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label for="sub_district_id" class="block text-sm font-medium text-slate-700">Sub district</label>
                    <select id="sub_district_id" name="sub_district_id" class="{{ $select }} border-slate-300">
                        <option value="">— none —</option>
                        @foreach ($subDistricts as $option)
                            <option value="{{ $option->id }}" data-district="{{ $option->district_id }}" @selected($subDistrict === (string) $option->id)>{{ $option->name_en }}</option>
                        @endforeach
                    </select>
                    @error('sub_district_id')<p class="mt-1 text-xs text-rose-600">{{ $message }}</p>@enderror
                </div>
            </div>
            <div>
                <label for="school_search" id="school_label" class="block text-sm font-medium text-slate-700">School</label>
                {{-- One box to type in and pick from. The select behind it holds the value,
                     and is what is left without JavaScript. --}}
                <div id="school_picker" class="relative" hidden>
                    <input type="text" id="school_search" role="combobox" aria-expanded="false" aria-controls="school_list"
                           aria-autocomplete="list" autocomplete="off" class="{{ $select }} border-slate-300">
                    <ul id="school_list" role="listbox" aria-labelledby="school_label" hidden
                        class="absolute z-10 mt-1 max-h-64 w-full overflow-y-auto rounded border border-slate-300 bg-white py-1 text-sm shadow-lg"></ul>
                </div>
                <select id="school_id" name="school_id" data-url="{{ route('admin.users.school-options') }}" class="{{ $select }} border-slate-300">
                    <option value="">— not in the list —</option>
                    @foreach ($schools as $option)
                        <option value="{{ $option['id'] }}" @selected($school === (string) $option['id'])>{{ $option['name'] }}</option>
                    @endforeach
                </select>
                <p id="school_status" role="status" class="mt-1 text-xs text-slate-500"></p>
                @error('school_id')<p class="mt-1 text-xs text-rose-600">{{ $message }}</p>@enderror
            </div>
            <x-admin.field name="school_name_other" label="School name, if not in the list" :value="$student->school_name_other" />
        </section>

        <section class="{{ $card }}">
            <h2 class="font-medium text-slate-900">Account</h2>
            @if ($mayEditAccount)
                <p class="text-xs text-slate-500">The family's login. A change here applies to every child on this account.</p>
                <div class="grid gap-4 sm:grid-cols-2">
                    <x-admin.field name="account_name" label="Account holder's name" required :value="$account->name" />
                    <x-admin.field name="phone" label="WhatsApp number" type="tel" :value="$account->phone"
                                   help="This is the login. A changed number is saved as not verified." />
                    <x-admin.field name="email" label="Email" type="email" :value="$account->email" />
                </div>
                <div class="grid gap-4 sm:grid-cols-2">
                    @foreach (['password' => 'New password', 'password_confirmation' => 'Repeat the new password'] as $name => $label)
                        <div>
                            <label for="{{ $name }}" class="block text-sm font-medium text-slate-700">{{ $label }}</label>
                            <input type="password" id="{{ $name }}" name="{{ $name }}" autocomplete="new-password" class="{{ $select }} border-slate-300">
                        </div>
                    @endforeach
                </div>
                @error('password')<p class="text-xs text-rose-600">{{ $message }}</p>@enderror
                <p class="text-xs text-slate-500">Leave empty to keep the password. A new one signs the family out everywhere.</p>
            @else
                <p class="text-sm text-slate-500">This child is on a panel user's account, so its login is not changed here.</p>
            @endif
        </section>

        <div class="flex items-center gap-3">
            <button type="submit" class="rounded bg-slate-900 px-4 py-2 text-sm font-medium text-white hover:bg-slate-700">Save changes</button>
            <a href="{{ route('admin.users.show', $student) }}" class="text-sm text-slate-600 hover:text-slate-900 underline">Cancel</a>
        </div>
    </form>

    <script>
        (function () {
            const district = document.getElementById('district_id');
            const sub = document.getElementById('sub_district_id');
            const school = document.getElementById('school_id');
            const search = document.getElementById('school_search');
            const picker = document.getElementById('school_picker');
            const list = document.getElementById('school_list');
            const status = document.getElementById('school_status');
            const typed = document.getElementById('school_name_other');
            const allSubs = [...sub.options].slice(1);
            let schools = [...school.options].slice(1).map(function (o) { return { id: o.value, name: o.text }; });
            let request = 0;
            let active = -1;

            function showSubs() {
                const chosen = sub.value;
                sub.length = 1;
                allSubs.filter(function (o) { return o.dataset.district === district.value; })
                    .forEach(function (o) { sub.add(o); });
                sub.value = chosen;
                if (sub.selectedIndex < 0) sub.value = '';
                sub.disabled = district.value === '';
            }

            // The select keeps one option, the chosen school: it is only the form value.
            function chosenName() {
                return school.value === '' ? '' : school.options[school.selectedIndex].text;
            }

            function open() {
                // The chosen school's own name is not a search: show everything.
                const words = search.value === chosenName() ? [] : search.value.toLowerCase().split(/\s+/).filter(Boolean);
                const found = schools.filter(function (s) {
                    const name = s.name.toLowerCase();
                    return words.every(function (word) { return name.includes(word); });
                });

                list.replaceChildren(...found.map(function (s) {
                    const item = document.createElement('li');
                    item.id = 'school_option_' + s.id;
                    item.setAttribute('role', 'option');
                    item.setAttribute('aria-selected', 'false');
                    item.className = 'cursor-pointer px-3 py-2 hover:bg-slate-100';
                    item.textContent = s.name;
                    // mousedown, so the box does not lose focus before the pick.
                    item.addEventListener('mousedown', function (e) { e.preventDefault(); pick(s); });
                    return item;
                }));

                if (found.length === 0) {
                    const none = document.createElement('li');
                    none.className = 'px-3 py-2 text-slate-500';
                    none.textContent = schools.length ? 'No school matches. Clear the box and type its name below.' : 'No schools to show.';
                    list.append(none);
                }

                active = -1;
                search.removeAttribute('aria-activedescendant');
                list.hidden = false;
                search.setAttribute('aria-expanded', 'true');
            }

            function close() {
                list.hidden = true;
                search.setAttribute('aria-expanded', 'false');
                search.removeAttribute('aria-activedescendant');
            }

            function choose(s) {
                school.length = 1;
                if (s) school.add(new Option(s.name, s.id, true, true));
                else school.value = '';
                search.value = chosenName();
            }

            function pick(s) {
                choose(s);
                typed.value = '';
                close();
            }

            function highlight(step) {
                const items = list.querySelectorAll('[role="option"]');
                if (items.length === 0) return;
                if (items[active]) {
                    items[active].classList.remove('bg-slate-100');
                    items[active].setAttribute('aria-selected', 'false');
                }
                active = (active + step + items.length) % items.length;
                items[active].classList.add('bg-slate-100');
                items[active].setAttribute('aria-selected', 'true');
                items[active].scrollIntoView({ block: 'nearest' });
                search.setAttribute('aria-activedescendant', items[active].id);
            }

            // A school already chosen stays editable even with no sub district on record.
            function ready() {
                search.disabled = sub.value === '' && school.value === '';
                search.placeholder = search.disabled ? 'Choose a sub district first' : 'Type a school name or code';
            }

            async function loadSchools() {
                const mine = ++request;
                schools = [];
                close();
                choose(null);
                ready();
                status.textContent = '';
                if (sub.value === '') return;

                status.textContent = 'Loading schools…';
                try {
                    const response = await fetch(school.dataset.url + '?sub_district_id=' + encodeURIComponent(sub.value), { headers: { Accept: 'application/json' } });
                    if (!response.ok) throw new Error(response.status);
                    const found = await response.json();
                    if (mine !== request) return;
                    schools = found;
                    status.textContent = found.length + ' schools';
                    if (document.activeElement === search) open();
                } catch (e) {
                    if (mine === request) status.textContent = 'The schools could not be loaded. Choose the sub district again.';
                }
            }

            district.addEventListener('change', function () { showSubs(); loadSchools(); });
            sub.addEventListener('change', loadSchools);
            search.addEventListener('focus', function () { search.select(); open(); });
            search.addEventListener('click', open);
            search.addEventListener('input', open);
            search.addEventListener('blur', function () {
                // Emptied means no school; half-typed text goes back to the chosen one.
                if (search.value.trim() === '') choose(null);
                search.value = chosenName();
                close();
            });
            search.addEventListener('keydown', function (e) {
                if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
                    e.preventDefault();
                    if (list.hidden) open();
                    highlight(e.key === 'ArrowDown' ? 1 : -1);
                } else if (e.key === 'Enter' && !list.hidden) {
                    // Picks from the list; never saves the form half-searched.
                    e.preventDefault();
                    const item = list.querySelectorAll('[role="option"]')[active === -1 ? 0 : active];
                    if (item) pick(schools.find(function (s) { return item.id === 'school_option_' + s.id; }));
                } else if (e.key === 'Escape' && !list.hidden) {
                    e.preventDefault();
                    search.value = chosenName();
                    close();
                }
            });
            // One or the other, never both.
            typed.addEventListener('input', function () { if (typed.value !== '') choose(null); });

            showSubs();

            // Swap the plain select for the searchable box.
            school.hidden = true;
            picker.hidden = false;
            choose(schools.find(function (s) { return s.id === school.value; }) || null);
            ready();
        })();
    </script>
@endsection
