@extends('admin.layout')

@section('title', $record->exists ? 'Edit question group' : 'New question group')
@section('heading', $record->exists ? $record->name : 'New question group')
@section('subheading', 'A passage or a video, then the questions about it.')

@section('content')
    @if ($record->exists)
        <x-admin.jump-links :links="[
            'group-details' => 'Group details',
            'group-questions' => 'Questions (' . $attached->count() . ')',
            'add-questions' => 'Add from the bank',
        ]" />
    @endif

    <div id="group-details" class="scroll-mt-4">
    <x-admin.form-shell :record="$record" route-name="admin.question-groups" label="group" files>
        <div class="grid gap-4 sm:grid-cols-2">
            <x-admin.field name="type" label="Type" type="select" required
                           :options="$types" :value="$record->type?->value"
                           help="What the student does before the questions." />

            <x-admin.field name="medium" label="Medium" type="select" required
                           :options="$mediums" :value="$record->medium?->value"
                           help="One medium per group — its name, passage and questions are all written in it, and only children reading that medium are shown it." />
        </div>

        <x-admin.field name="name" label="Name" required :value="$record->name"
                       help="What the tile says on the home screen." />

        <x-admin.field name="description" label="Description" type="textarea" rows="2"
                       :value="$record->description" />

        {{--
            Both content fields are always shown rather than switched by JS: the
            panel carries no framework, and a field that vanishes is worse than one
            that is plainly labelled. Whichever the type does not use is cleared on
            save, so a leftover passage can never sit invisibly on a quiz group.
        --}}
        <x-admin.field name="reference_text" label="Passage to read" type="textarea" rows="10"
                       :value="$record->reference_text"
                       help="Required for “Read and answer”. Ignored by the other types." />

        <x-admin.field name="video_url" label="Video link" :value="$record->video_url"
                       help="Required for “Watch and answer”. A YouTube link." />

        <div>
            <label for="icon" class="block text-sm font-medium text-slate-700">Icon</label>
            <p class="text-xs text-slate-500">
                PNG or WebP, up to 1 MB. The app draws this on its own background, so it
                needs a transparent one — a JPEG would arrive in a white box.
            </p>

            @if ($record->exists && $record->iconUrl())
                <div class="mt-2 flex items-center gap-3">
                    <img src="{{ $record->iconUrl() }}" alt=""
                         class="h-16 w-16 rounded border border-slate-200 object-contain">
                    <button form="remove-icon" class="text-sm text-rose-600 underline">Remove</button>
                </div>
            @endif

            <input type="file" id="icon" name="icon" accept="image/png,image/webp"
                   class="mt-2 block w-full text-sm text-slate-600 file:mr-3 file:rounded file:border-0 file:bg-slate-100 file:px-3 file:py-2 file:text-sm">
            @error('icon')<p class="mt-1 text-xs text-rose-600">{{ $message }}</p>@enderror
        </div>

        {{--
            Photos: read-and-answer sets only, shown in the app as a swipeable
            carousel above the passage (one photo is just a picture). Always on
            screen, like the passage, and refused on save for any other type.
        --}}
        <div>
            <label for="photos" class="block text-sm font-medium text-slate-700">Photos</label>
            <p class="text-xs text-slate-500">
                For “Read and answer” only. JPEG, PNG or WebP, up to 4 MB each, at most
                {{ \App\Models\QuestionGroup::MAX_PHOTOS }}. More than one is shown as a carousel,
                in the order uploaded.
            </p>

            @php $photos = $record->exists ? $record->getMedia(\App\Models\QuestionGroup::PHOTOS) : collect(); @endphp

            @if ($photos->isNotEmpty())
                <ul class="mt-2 flex flex-wrap gap-3">
                    @foreach ($photos as $i => $photo)
                        <li class="flex flex-col items-center gap-1">
                            <img src="{{ $photo->getFullUrl() }}" alt="Photo {{ $loop->iteration }}"
                                 class="h-20 w-28 rounded border border-slate-200 object-cover">
                            <button form="remove-photo-{{ $photo->id }}" class="text-xs text-rose-600 underline">Remove</button>
                        </li>
                    @endforeach
                </ul>
                @unless ($record->type?->allowsPhotos())
                    <p class="mt-1 text-xs text-amber-700">
                        This set is not “Read and answer”, so these photos are kept but not shown in the app.
                    </p>
                @endunless
            @endif

            <input type="file" id="photos" name="photos[]" multiple accept="image/jpeg,image/png,image/webp"
                   class="mt-2 block w-full text-sm text-slate-600 file:mr-3 file:rounded file:border-0 file:bg-slate-100 file:px-3 file:py-2 file:text-sm">
            @error('photos')<p class="mt-1 text-xs text-rose-600">{{ $message }}</p>@enderror
            @error('photos.*')<p class="mt-1 text-xs text-rose-600">{{ $message }}</p>@enderror
        </div>

        <div class="grid gap-4 sm:grid-cols-3">
            <x-admin.field name="grade_id" label="Class" type="select" :options="$grades"
                           :value="$record->grade_id" placeholder="— Any class —"
                           help="Served to this class and every class above it. Leave empty for any." />

            <x-admin.field name="subject_id" label="Subject" type="select" :options="$subjects"
                           :value="$record->subject_id" placeholder="— None —" />

            <x-admin.exam-category :category="$formCategory" />
        </div>

        <div class="grid gap-4 sm:grid-cols-3">
            <x-admin.field name="starts_at" label="Starts" type="datetime-local"
                           :value="$record->starts_at?->format('Y-m-d\TH:i')"
                           help="Leave empty to start straight away." />

            <x-admin.field name="ends_at" label="Ends" type="datetime-local"
                           :value="$record->ends_at?->format('Y-m-d\TH:i')"
                           help="Leave empty to run until switched off." />

            <x-admin.field name="order" label="Order" type="number" required
                           :value="$record->order ?? 0" />
        </div>

        <x-admin.field name="is_active" label="Active" type="checkbox" :value="$record->is_active ?? true"
                       help="Off hides it everywhere. On, it appears on the app's Quizzes screen." />

        <x-admin.field name="is_featured" label="Feature on the home screen" type="checkbox"
                       :value="$record->is_featured ?? false"
                       help="Promotes it to the home screen, under “Start practising”. Everything active is on the Quizzes screen whether it is featured or not — this is for the few worth interrupting the home screen for." />
    </x-admin.form-shell>
    </div>

    @if ($record->exists && $record->iconUrl())
        {{-- Outside the main form: HTML forbids nesting one form inside another. --}}
        <form id="remove-icon" method="POST" action="{{ route('admin.question-groups.icon.destroy', $record) }}">
            @csrf @method('DELETE')
        </form>
    @endif

    @if ($record->exists)
        @foreach ($record->getMedia(\App\Models\QuestionGroup::PHOTOS) as $photo)
            <form id="remove-photo-{{ $photo->id }}" method="POST"
                  action="{{ route('admin.question-groups.photos.destroy', [$record, $photo->id]) }}">
                @csrf @method('DELETE')
            </form>
        @endforeach

        @include('admin.question-groups.partials.questions')
    @endif
@endsection
