{{--
    The enrolment half of a place listing's filter form: which students to
    count, what "active" means, and what to sort by. Included inside the form.
--}}
<x-admin.field name="joined_from" label="Registered from" type="date" :value="request('joined_from')" />
<x-admin.field name="joined_to" label="Registered to" type="date" :value="request('joined_to')" />
<x-admin.field name="active_days" label="Active means seen in" type="select"
               :options="$activeDayChoices" :value="$enrolment->activeDays" placeholder="Default" />
<x-admin.field name="students" label="Students" type="select"
               :options="$studentChoices" :value="request('students')" placeholder="Any" />
<x-admin.field name="order" label="Sort by" type="select"
               :options="$orderChoices" :value="request('order')" placeholder="Name" />
