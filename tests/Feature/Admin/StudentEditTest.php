<?php

declare(strict_types=1);

use App\Models\ExamCategory;
use App\Models\Grade;
use App\Models\School;
use App\Models\Student;
use App\Models\SubDistrict;
use App\Models\User;
use Database\Seeders\ExamCategorySeeder;
use Database\Seeders\GeographySeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\TaxonomySeeder;
use Illuminate\Support\Facades\Hash;

/**
 * An administrator correcting a child's profile and the family's login.
 */
beforeEach(function () {
    $this->seed(RoleSeeder::class);
    $this->seed(GeographySeeder::class);
    $this->seed(TaxonomySeeder::class);
    $this->seed(ExamCategorySeeder::class);

    $this->admin = User::factory()->admin()->create();
});

/** What the edit form posts when nothing has been touched. */
function studentForm(Student $student, array $changes = []): array
{
    $student = $student->fresh(['account']);

    return [...[
        'name' => $student->name,
        'gender' => $student->gender,
        'dob' => $student->dob?->format('Y-m-d'),
        'medium_preference' => $student->medium_preference->value,
        'exam_category_id' => $student->exam_category_locked ? $student->exam_category_id : null,
        'grade_id' => $student->grade_id,
        'district_id' => $student->district_id,
        'sub_district_id' => $student->sub_district_id,
        'school_id' => $student->school_id,
        'school_name_other' => $student->school_name_other,
        'account_name' => $student->account->name,
        'phone' => $student->account->phone,
        'email' => $student->account->email,
    ], ...$changes];
}

function schoolInSubDistrict(SubDistrict $sub, string $code = 'E1'): School
{
    return School::query()->create([
        'code' => $code, 'name_en' => "SCHOOL {$code}", 'is_active' => true,
        'sub_district_id' => $sub->id, 'district_id' => $sub->district_id,
        'state_id' => $sub->district()->value('state_id'),
    ]);
}

it('shows the edit screen, linked from the list and the student page', function () {
    $student = makeStudent(4);
    $this->actingAs($this->admin);

    $this->get(route('admin.users.index'))->assertSee(route('admin.users.edit', $student));
    $this->get(route('admin.users.show', $student))->assertSee(route('admin.users.edit', $student));
    $this->get(route('admin.users.edit', $student))->assertOk()->assertSee('Sub district');
});

it('saves the child and account details, with names in capitals', function () {
    $student = makeStudent(4);

    $this->actingAs($this->admin)->put(route('admin.users.update', $student), studentForm($student, [
        'name' => 'anu joseph', 'gender' => 'female', 'dob' => '2016-05-01', 'medium_preference' => 'en',
        'account_name' => 'mary joseph', 'phone' => '+91 98470 33333', 'email' => 'mary@example.com',
    ]))->assertRedirect(route('admin.users.show', $student))->assertSessionHasNoErrors();

    $student->refresh();
    expect($student->name)->toBe('ANU JOSEPH')
        ->and($student->gender)->toBe('female')
        ->and($student->medium_preference->value)->toBe('en')
        ->and($student->account->name)->toBe('MARY JOSEPH')
        ->and($student->account->phone)->toBe('9847033333')
        ->and($student->account->email)->toBe('mary@example.com');
});

it('moves the school, and the geography follows it', function () {
    $student = makeStudent(4);
    $sub = SubDistrict::query()->firstOrFail();
    $school = schoolInSubDistrict($sub);

    $this->actingAs($this->admin)->put(route('admin.users.update', $student), studentForm($student, [
        'district_id' => $sub->district_id, 'sub_district_id' => $sub->id,
        'school_id' => $school->id, 'school_name_other' => null,
    ]))->assertSessionHasNoErrors();

    expect($student->fresh())->school_id->toBe($school->id)
        ->sub_district_id->toBe($sub->id)
        ->district_id->toBe($sub->district_id);

    $this->getJson(route('admin.users.school-options', ['sub_district_id' => $sub->id]))
        ->assertOk()->assertJsonFragment(['id' => $school->id]);
});

it('refuses a school outside the chosen sub district', function () {
    $student = makeStudent(4);
    [$first, $second] = SubDistrict::query()->take(2)->get()->all();
    $school = schoolInSubDistrict($second);

    $this->actingAs($this->admin)->put(route('admin.users.update', $student), studentForm($student, [
        'district_id' => $first->district_id, 'sub_district_id' => $first->id,
        'school_id' => $school->id, 'school_name_other' => null,
    ]))->assertSessionHasErrors('school_id');
});

it('moves a child to another exam category, parking their points, and back to automatic', function () {
    $student = makeStudent(4);
    $student->forceFill(['points_total' => 500])->saveQuietly();
    $lss = $student->exam_category_id;
    $other = ExamCategory::query()->whereKeyNot($lss)->where('uses_grades', false)->firstOrFail();
    $other->update(['is_active' => true]);

    $this->actingAs($this->admin)->put(route('admin.users.update', $student), studentForm($student, [
        'exam_category_id' => $other->id,
    ]))->assertSessionHasNoErrors();

    expect($student->fresh())->exam_category_id->toBe($other->id)
        ->exam_category_locked->toBeTrue()
        ->points_total->toBe(0);

    $this->put(route('admin.users.update', $student), studentForm($student, ['exam_category_id' => null]))
        ->assertSessionHasNoErrors();

    expect($student->fresh())->exam_category_id->toBe($lss)
        ->exam_category_locked->toBeFalse()
        ->points_total->toBe(500);
});

it('refuses a class that is not part of the chosen exam', function () {
    $student = makeStudent(4);
    $nine = Grade::query()->where('number', 9)->firstOrFail();
    $category = ExamCategory::query()->findOrFail($student->exam_category_id);
    $category->grades()->detach($nine->id);

    $this->actingAs($this->admin)->put(route('admin.users.update', $student), studentForm($student, [
        'exam_category_id' => $category->id, 'grade_id' => $nine->id,
    ]))->assertSessionHasErrors('grade_id');
});

it('leaves an older Malayalam name alone when something else is edited', function () {
    $student = makeStudent(4, ['name' => 'അനു']);

    $this->actingAs($this->admin)->put(route('admin.users.update', $student), studentForm($student, ['gender' => 'male']))
        ->assertSessionHasNoErrors();

    expect($student->fresh())->name->toBe('അനു')->gender->toBe('male');
});

it('sets a new password and signs the family out', function () {
    $student = makeStudent(4);
    $student->account->createToken('phone');

    $this->actingAs($this->admin)->put(route('admin.users.update', $student), studentForm($student, [
        'password' => 'newpass1', 'password_confirmation' => 'newpass1',
    ]))->assertSessionHasNoErrors();

    expect(Hash::check('newpass1', $student->account->fresh()->password))->toBeTrue()
        ->and($student->account->tokens()->count())->toBe(0);
});

it('refuses a number another account uses', function () {
    $student = makeStudent(4);
    User::factory()->create(['phone' => '9847044444']);

    $this->actingAs($this->admin)->put(route('admin.users.update', $student), studentForm($student, ['phone' => '9847044444']))
        ->assertSessionHasErrors('phone');
});

it('never changes a panel user\'s login from a student screen', function () {
    $student = makeStudent(4);
    $student->account->assignRole('super_admin');
    $password = $student->account->password;

    $this->actingAs($this->admin)->put(route('admin.users.update', $student), studentForm($student, [
        'phone' => '9847055555', 'password' => 'newpass1', 'password_confirmation' => 'newpass1',
    ]))->assertSessionHasNoErrors();

    expect($student->account->fresh())->password->toBe($password)->phone->not->toBe('9847055555');
});

it('is for administrators only', function () {
    $student = makeStudent(4);
    $editor = User::factory()->create();
    $editor->assignRole('content_editor');

    $this->actingAs($editor)->get(route('admin.users.edit', $student))->assertForbidden();
    $this->put(route('admin.users.update', $student), studentForm($student))->assertForbidden();
    $this->get(route('admin.users.school-options'))->assertForbidden();
    $this->get(route('admin.users.show', $student))->assertDontSee(route('admin.users.edit', $student));
});
