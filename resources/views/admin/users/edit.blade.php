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
                <label for="school_search" class="block text-sm font-medium text-slate-700">School</label>
                <input type="search" id="school_search" placeholder="Type to narrow the list by name or code" class="{{ $select }} border-slate-300">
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
            const status = document.getElementById('school_status');
            const typed = document.getElementById('school_name_other');
            const allSubs = [...sub.options].slice(1);
            let schools = [...school.options].slice(1).map(function (o) { return { id: o.value, name: o.text }; });
            let request = 0;

            function showSubs() {
                const chosen = sub.value;
                sub.length = 1;
                allSubs.filter(function (o) { return o.dataset.district === district.value; })
                    .forEach(function (o) { sub.add(o); });
                sub.value = chosen;
                if (sub.selectedIndex < 0) sub.value = '';
                sub.disabled = district.value === '';
            }

            function showSchools() {
                const chosen = school.value;
                const term = search.value.trim().toLowerCase();
                school.length = 1;
                schools.filter(function (s) { return String(s.id) === chosen || s.name.toLowerCase().includes(term); })
                    .forEach(function (s) { school.add(new Option(s.name, s.id)); });
                school.value = chosen;
            }

            async function loadSchools() {
                const mine = ++request;
                schools = [];
                school.value = '';
                search.value = '';
                showSchools();
                status.textContent = '';
                if (sub.value === '') return;

                status.textContent = 'Loading schools…';
                try {
                    const response = await fetch(school.dataset.url + '?sub_district_id=' + encodeURIComponent(sub.value), { headers: { Accept: 'application/json' } });
                    if (!response.ok) throw new Error(response.status);
                    const list = await response.json();
                    if (mine !== request) return;
                    schools = list;
                    showSchools();
                    status.textContent = list.length + ' schools';
                } catch (e) {
                    if (mine === request) status.textContent = 'The schools could not be loaded. Choose the sub district again.';
                }
            }

            district.addEventListener('change', function () { showSubs(); loadSchools(); });
            sub.addEventListener('change', loadSchools);
            search.addEventListener('input', showSchools);
            // One or the other, never both.
            school.addEventListener('change', function () { if (school.value !== '') typed.value = ''; });
            typed.addEventListener('input', function () { if (typed.value !== '') school.value = ''; });

            showSubs();
        })();
    </script>
@endsection
