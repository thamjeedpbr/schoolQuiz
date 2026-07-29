# Introduction

The student API for the School Quiz app - one question bank, a continuous feed, and rankings across seven scopes.

<aside>
    <strong>Base URL</strong>: <code>http://schoolquiz.test</code>
</aside>

    Everything here is consumed by the Flutter app. The administration panel is a
    server-rendered Blade site under `/admin` and has **no endpoints on this API**.

    ## An account is not a student

    One login holds one or more students. Everything about learning - class, school,
    medium, answers, points, streaks, badges and every ranking - belongs to the
    **student**, never to the account.

    Which student a request acts as comes from the **token**, never from a header or
    a request body. `POST /students/{id}/token` is how the app switches child. An
    endpoint that acts for a child, called with an account-level token, returns
    `NO_STUDENT_SELECTED`.

    ## Three response shapes, and only three

    ```jsonc
    { "success": true,  "message": "...", "data": { ... }, "meta": null }
    { "success": true,  "data": [ ... ],  "meta": { "current_page": 1, "per_page": 20, "total": 134, "last_page": 7 } }
    { "success": false, "message": "...", "errors": { "field": ["..."] }, "error_code": "VALIDATION_ERROR" }
    ```

    Branch on `error_code`, not on the message text - the codes are stable, the prose is not.

    ## There are no quizzes

    `GET /feed/next` hands out **one** question at a time. The student answers it via
    `POST /answers`, sees the result, then asks for the next. A question answered
    correctly is never served to that student again; one answered wrongly comes back
    later until it is right.

    **The feed response never contains the answer.** No `is_correct`, no correct
    option, no `explanation` - those appear only in the response to `POST /answers`,
    after the student has committed.

