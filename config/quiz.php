<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Languages
    |--------------------------------------------------------------------------
    | Translatable content is stored as {"ml": "...", "en": "..."} JSON. Adding a
    | language here is all that is needed - no migration.
    */

    'locales' => ['ml', 'en'],

    // Interface labels only. Questions are separate single-medium rows and never
    // pass through this. English because the app's own copy is English - a
    // request with no Accept-Language should not get Malayalam labels on an
    // otherwise English screen.
    'fallback_locale' => 'en',

    /*
    |--------------------------------------------------------------------------
    | Feed
    |--------------------------------------------------------------------------
    | How many questions are served at a time, how many of those slots may go to
    | due review questions, and how long a served-but-unanswered question is
    | reserved before it returns to the pool.
    */

    'feed' => [
        // One question at a time: the student answers, sees the result, then asks
        // for the next one. Raise both to hand out a batch instead.
        'default_limit' => 1,
        'max_limit' => 1,

        // Roughly one in every three questions is a previously wrong one coming
        // back. With a batch of one that becomes "every third question".
        'review_ratio' => 0.34,

        'serve_grace_minutes' => 30,

        // How long a question counts as new after it is first published and
        // verified: the journey map announces it, and it pays extra XP.
        'new_question_days' => 14,

        // When a student has answered everything available, hand back questions
        // they have already retired, at random, as revision. Set false to show
        // the finish line instead. Revision answers are graded and explained but
        // score nothing - otherwise a small bank becomes a points farm.
        'revise_when_exhausted' => true,
    ],

    /*
    |--------------------------------------------------------------------------
    | Special days (question groups of type `quiz`)
    |--------------------------------------------------------------------------
    | Played `set_size` questions at a time: the next set opens once every
    | question of the one before has been answered, right or wrong. The day's
    | own leaderboard is read from the answers and kept this many seconds.
    */

    'groups' => [
        'set_size' => 5,
        'leaderboard_cache_seconds' => 60,
    ],

    /*
    |--------------------------------------------------------------------------
    | Difficulty progression
    |--------------------------------------------------------------------------
    | Per student, per subject. Promote easy -> medium -> hard once the rolling
    | window is accurate enough; demote so a struggling student is not stranded.
    */

    'difficulty' => [
        'promote_window' => 10,
        'promote_accuracy' => 75,
        'demote_accuracy' => 40,
    ],

    /*
    |--------------------------------------------------------------------------
    | Review ladder
    |--------------------------------------------------------------------------
    | A wrong answer comes back after ladder[wrong_attempts]; the final interval
    | repeats. Answering correctly retires the question permanently.
    */

    'review' => [
        'ladder' => ['1 hour', '6 hours', '1 day', '3 days', '7 days'],
    ],

    /*
    |--------------------------------------------------------------------------
    | Scoring
    |--------------------------------------------------------------------------
    | Points are the ranking currency.
    |
    | Getting a question right on a later attempt still earns points, just fewer
    | each time. That keeps a second chance worth taking while removing any
    | incentive to miss on purpose: a retry can never be worth more than getting
    | it right first time, so the leaderboards stay honest without ever handing
    | a correct answer a zero.
    */

    'scoring' => [
        'points' => ['easy' => 5, 'medium' => 10, 'hard' => 15],
        'wrong_points' => 0,

        // Multiplier by attempt: 1st full, 2nd 60%, 3rd 40%, 4th 25%.
        // The last value repeats for every further attempt.
        'attempt_decay' => [1.0, 0.6, 0.4, 0.25],

        // A correct answer never scores nothing, however many tries it took.
        'min_points' => 1,

        'daily_cap' => 300,
        'speed_bonus' => [
            'enabled' => true,
            'within_ms' => 8000,
            'bonus' => 2,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Daily quiz
    |--------------------------------------------------------------------------
    | One fixed set a day, the same for every student in a class and medium.
    | Each question in it can be answered once; after that the day's quiz is
    | done. A right answer earns `points_multiplier` times its ordinary
    | first-attempt value (no speed bonus - the set is not timed). The daily
    | scoring cap still applies. See docs/daily-quiz.md.
    */

    'daily_quiz' => [
        'size' => 5,
        'points_multiplier' => 2,
    ],

    /*
    |--------------------------------------------------------------------------
    | Panel settings - defaults
    |--------------------------------------------------------------------------
    | Switches an administrator flips under System -> Settings. These are only
    | the values used until somebody saves the screen; after that the
    | `settings` table wins. Read through Support\AppSettings.
    |
    | show_answer_explanations: whether the answer response carries the
    | question's explanation at all. A question must also have its own
    | `show_explanation` ticked (the default) for it to be shown.
    |
    | extra_students_enabled: whether a family can buy (and an administrator
    | grant) child slots beyond what the plan includes. Off, a family has
    | exactly the plan's children; slots already granted are still honoured.
    */

    'settings' => [
        'show_answer_explanations' => false,
        'extra_students_enabled' => false,
        // off | otp | whatsapp - see Enums\PhoneVerificationMethod. Off until an
        // administrator chooses, so existing app builds keep working.
        'phone_verification_method' => 'off',
        // On: learning endpoints answer PROFILE_INCOMPLETE until an older account
        // adds its WhatsApp number, gender and school. Off until every app build
        // in use can show the "Complete your profile" screen.
        'require_complete_profile' => false,
        // On: the home screen congratulates a top-ten child with their best
        // certificate, and the leaderboard offers one for their own place.
        'certificates_enabled' => true,
        // XP for every level past the last one set up under Levels.
        'level_endless_step' => 2600,
        // The lowest place the leaderboard's certificate is offered for: 10 means
        // 1st to 10th. -1 means no limit - every place on the board earns one.
        'certificate_rank_limit' => -1,
        // On: the WhatsApp assistant answers families who message our number -
        // docs/whatsapp-assistant.md. Off until an administrator turns it on.
        'whatsapp_assistant' => false,
        // How the assistant asks questions and signs families up: 'form' (a
        // WhatsApp Flow, once Meta has published it - chat until then) or 'chat'.
        'whatsapp_quiz_style' => 'form',
        'whatsapp_register_style' => 'form',
        // The push reminder to families whose children have not done today's daily
        // quiz: off until an administrator turns it on, at an India time, in
        // wording they can change. {names} becomes the children's names.
        'daily_quiz_reminder' => false,
        'daily_quiz_reminder_time' => '19:00',
        'daily_quiz_reminder_title' => [
            'en' => 'Daily Quiz time! 🎯',
            'ml' => 'ഡെയ്‌ലി ക്വിസ് സമയമായി! 🎯',
        ],
        'daily_quiz_reminder_body' => [
            'en' => "Today's Daily Quiz is waiting for {names}. Right answers earn double points!",
            'ml' => 'ഇന്നത്തെ ഡെയ്‌ലി ക്വിസ് കാത്തിരിക്കുന്നു: {names}. ശരിയുത്തരത്തിന് ഇരട്ടി പോയിന്റ്!',
        ],
        // The app screens that cannot be screenshotted or recorded, from
        // Enums\AppScreen. Only the questions, until an administrator changes it.
        'screenshot_blocked_screens' => ['questions'],
        // How often each group of leaderboards is rebuilt, in minutes; 0 means
        // nightly at 01:15. Set under System -> Settings -> Leaderboards, from
        // Services\Ranking\LeaderboardRefresher::INTERVALS (1 is the fastest:
        // the scheduler runs once a minute).
        'leaderboard_refresh_today' => 10,
        'leaderboard_refresh_today_detail' => 30,
        'leaderboard_refresh_longer' => 0,
        // Where new uploads are kept: 'public'/'local' are this server, 'cloud_<id>'
        // a bucket set up under Settings -> Uploads and storage. See
        // docs/uploads-and-storage.md. Files already saved stay where they are.
        'storage_disk' => env('MEDIA_DISK', 'public'),
        'private_storage_disk' => 'local',
        // Compression of every picture kept: longest side in pixels, quality out
        // of 100, and 'webp' (smallest) or 'keep' (same format as uploaded).
        'compress_images' => true,
        'image_format' => 'webp',
        'image_quality' => 82,
        'image_max_side' => 1920,
        // Everything else kept - today that is SVG artwork.
        'compress_files' => true,
    ],

    /*
    |--------------------------------------------------------------------------
    | Uploads
    |--------------------------------------------------------------------------
    | A picture already this small is stored as it is: re-encoding it would cost
    | quality and save nothing anyone could notice.
    */

    'uploads' => [
        'skip_below_kb' => 10,
    ],

    /*
    |--------------------------------------------------------------------------
    | Phone verification
    |--------------------------------------------------------------------------
    | Used by registration, phone login and password reset when the method under
    | System -> Settings is not "off". Both methods share these limits.
    |
    | A six-digit OTP is guessable, so the attempt counter is what makes it safe.
    | The WhatsApp method's code is a long random string and is only ever
    | accepted from a signed webhook naming the matching sender number.
    */

    'phone_verification' => [
        // A typed six-digit code. Meta's approved template states this number too.
        'expires_minutes' => 10,
        // The message the family sends us. Its code is ten random characters, so
        // it can safely wait longer than six digits can.
        'whatsapp_expires_minutes' => 60,
        'max_attempts' => 5,
        'otp_length' => 6,
        // How long a proven number may wait before registration/login/reset spends it.
        'spend_within_minutes' => 60,
        'resend_cooldown_seconds' => 60,
        'max_per_day' => 10,
        // The word the student's message starts with: "VERIFY ABCD2345".
        'keyword' => 'VERIFY',
        // The same for a sign-up, whose message also carries its registration ID.
        'register_keyword' => 'REGISTER',
        // The "Open app" button on the "you're verified" WhatsApp reply. One
        // https address: a phone with the iOS/Android app opens the app (the
        // apps claim it as a Universal Link / App Link), any other phone opens
        // the website. Defaults to the website's /app, not its home page.
        'open_app_url' => (string) env('APP_OPEN_URL', rtrim((string) env('FRONTEND_URL', 'https://hywill.in'), '/').'/app'),
    ],

    /*
    |--------------------------------------------------------------------------
    | WhatsApp assistant
    |--------------------------------------------------------------------------
    | The menu families get when they message our number - see
    | docs/whatsapp-assistant.md. Switched on under System -> Settings.
    */

    'whatsapp_assistant' => [
        // The website the menu's buttons open. Local development sets
        // FRONTEND_URL to its own address; with none set, the live site.
        'site_url' => rtrim((string) env('FRONTEND_URL', 'https://hywill.in'), '/'),
        // How long a sign-in link behind a button works. It signs somebody in
        // without a password, so it works once and only goes to their own number.
        'link_minutes' => 60,
        // A reset link is spent when the new password is submitted, not when it
        // opens.
        'reset_link_minutes' => 60,
        // Per number. Replies cap two bots answering each other; links cap how
        // many sign-in proofs one number can mint.
        'replies_per_hour' => 30,
        'links_per_hour' => 10,
        // Free demos (five questions each) a number with no account may start a
        // day (India's day). One by default: five questions, then only Register.
        'demos_per_day' => 1,
        // How long a registration form sent to a number stays usable.
        'form_hours' => 24,
        // Questions in one set, in the chat or the form, before a summary.
        'set_size' => 5,
        // Feed questions a day a child who has not paid (a trial, or no plan)
        // may answer here. 0: they play the daily quiz, once a day, and nothing
        // else. Paid families are not counted. Above 0, a lapsed account is
        // also held to subscription.lapsed_daily_limit, like everywhere else.
        'free_questions_per_day' => 0,
        // Registration in the chat: rows per page of districts / sub-districts.
        'list_page' => 9,
        // WhatsApp lets us send free-form messages this long after the family's
        // own last message - the payment confirmation needs it open.
        'window_hours' => 24,
    ],

    /*
    |--------------------------------------------------------------------------
    | Help desk
    |--------------------------------------------------------------------------
    | Student support threads - see docs/help-desk.md. Screenshots are kept on
    | the private disk and handed out as signed links that expire after
    | `attachment_url_minutes`.
    */

    'support' => [
        'max_attachments' => 4,
        'max_attachment_kb' => 5120,
        'message_max_length' => 2000,
        'attachment_url_minutes' => 60,
        'per_page' => 20,
    ],

    /*
    |--------------------------------------------------------------------------
    | XP
    |--------------------------------------------------------------------------
    | XP decides a student's level and nothing else; points decide the
    | leaderboards. Both correct and wrong shrink with scoring.attempt_decay, and
    | a correct answer must stay worth more than twice a wrong one, or
    | wrong-then-right would match right-first-time.
    |
    | new_question_multiplier: a question that went live after the student joined
    | and within feed.new_question_days, answered right first time.
    */

    'xp' => [
        'correct' => 10,
        'wrong' => 2,
        'new_question_multiplier' => 2,
    ],

    /*
    |--------------------------------------------------------------------------
    | Subscriptions
    |--------------------------------------------------------------------------
    | One subscription per STUDENT per exam category - see docs/subscriptions.md.
    | Plans are sold per exam category (`plans.exam_category_id`), so an LSS
    | child and a USS child on one account are on two plans at two prices. Every
    | student gets a `trial_days` free trial in each category they are in.
    |
    | max_students is how many children one account may hold. Each carries their
    | own plan, so this is a plain cap, not something a plan sells. An account
    | that already had more keeps them - the cap refuses new ones, it removes
    | nobody.
    |
    | A lapsed family (never subscribed, or expired) keeps the daily habit, not
    | the feed: lapsed_daily_limit is 0, so the daily quiz - once a day, like
    | everyone - is all they can play, and asking for any other question is
    | refused with SUBSCRIPTION_REQUIRED, which the apps turn into a "see plans"
    | popup. Raise it to let them answer that many feed questions a day too.
    */

    'subscription' => [
        'trial_days' => 7,
        'max_students' => 5,
        // Only a fallback for subscriptions from before plans moved to students.
        'included_students' => 1,
        'lapsed_daily_limit' => 0,
        'currency' => 'INR',

        // The plan whose features an account gets when it has no paid plan -
        // lapsed, or never subscribed. Its features are edited in the admin
        // panel like any other plan's. See docs/subscriptions.md, "Features".
        'free_plan_code' => 'FREE',
    ],

    /*
    |--------------------------------------------------------------------------
    | Password reset
    |--------------------------------------------------------------------------
    | A short numeric code emailed to the account, not a link: the client is a
    | phone app, and a child reads the code out of the email and types it in.
    |
    | Short codes are guessable, so the window is deliberately narrow and a code
    | burns itself after a few wrong guesses. Rate limiting caps guesses per
    | minute; only the attempt counter caps guesses per code.
    */

    'password_reset' => [
        'code_length' => 6,
        'expires_minutes' => 15,
        'max_attempts' => 5,

        // Where the emailed reset link points. The Nuxt app owns that screen, so
        // this is the frontend origin, not this API's. Must be set in production
        // or the link in the email goes to localhost.
        'link_base' => rtrim((string) env('FRONTEND_URL', 'https://hywill.in'), '/').'/auth/reset-password',

        // WhatsApp delivery, for accounts that registered with a phone number
        // and no email address. Both limits exist because the endpoint is
        // unauthenticated and sends on our own WhatsApp number: uncapped, anyone
        // could get that number flagged for spam, which would take every other
        // message it sends down with it.
        'resend_cooldown_seconds' => 60,
        'max_per_day' => 10,
    ],

    /*
    |--------------------------------------------------------------------------
    | First administrator
    |--------------------------------------------------------------------------
    | Seeded so a fresh install has a way into the Blade panel at /admin.
    | Change the password before this is reachable from anywhere real.
    */

    'admin' => [
        'name' => env('ADMIN_NAME', 'Administrator'),
        'email' => env('ADMIN_EMAIL', 'admin@schoolquiz.test'),
        'password' => env('ADMIN_PASSWORD', 'admin1234'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Sign-in history
    |--------------------------------------------------------------------------
    | Each sign-in and how it happened (password, OTP, WhatsApp), shown on the
    | admin student page. Pruned nightly after this many days.
    */

    'sign_ins' => [
        'retention_days' => (int) env('SIGN_IN_RETENTION_DAYS', 365),

        // Rows shown on the student page.
        'shown' => 20,
    ],

    /*
    |--------------------------------------------------------------------------
    | Enrolment counts (admin schools and geography screens)
    |--------------------------------------------------------------------------
    | "Active" on those screens means the child opened the app within this many
    | days. The screen lets an admin pick one of `active_day_choices` instead.
    */

    'enrolment' => [
        'active_days' => 7,
        'active_day_choices' => [1, 7, 30, 90],
    ],

    /*
    |--------------------------------------------------------------------------
    | Ranking
    |--------------------------------------------------------------------------
    */

    'ranking' => [
        // The most places any board lists - the live leaderboards and the
        // archived toppers alike. There is no second page: a child further down
        // gets their own place beside the list (`meta.me`), never rank 11 onwards.
        'board_size' => 10,
        'topper_count' => 10,

        // The home screen's "you are the topper" banner and certificate only
        // count a board with at least this many students on it - first of one
        // is not winning anything.
        'title_min_board' => 2,

        // The home screen's certificate goes down to this place on a live board,
        // until an admin sets that board's own limit (System -> Settings ->
        // Certificates, AppSettings::homeCertificateRank()).
        'certificate_max_rank' => 10,
    ],

    /*
    |--------------------------------------------------------------------------
    | AI question generation
    |--------------------------------------------------------------------------
    | Which models exist, and on whose keys, is data (ai_models rows in the
    | panel). These are the knobs of the machinery around them.
    */

    'ai' => [
        // Questions asked for per API call. One giant call for 50 questions
        // times out and truncates; several small ones do not.
        'chunk_size' => (int) env('AI_CHUNK_SIZE', 10),

        // The most an editor may request in one batch.
        'max_count' => (int) env('AI_MAX_COUNT', 50),

        'timeout_seconds' => (int) env('AI_TIMEOUT_SECONDS', 180),
        'max_output_tokens' => (int) env('AI_MAX_OUTPUT_TOKENS', 8000),
        'temperature' => (float) env('AI_TEMPERATURE', 0.7),

        // Real bank questions shown to the model as style examples.
        'sample_questions' => 3,
    ],

    /*
    |--------------------------------------------------------------------------
    | Push notifications
    |--------------------------------------------------------------------------
    | Delivered through Firebase Cloud Messaging, which reaches Android phones
    | and browsers alike. The service account is pasted in the panel (System ->
    | Push notifications) and stored encrypted; FCM_CREDENTIALS is the fallback
    | for a server that prefers it in the environment. See
    | docs/push-notifications.md.
    */

    'push' => [
        // Where a push is delivered. iOS devices still register, and are skipped
        // until the iOS app ships - then add 'ios' (Firebase relays to APNs).
        'platforms' => ['android', 'web'],

        // A path to the service-account JSON file, or the JSON itself.
        'credentials' => env('FCM_CREDENTIALS'),

        // What a tapped browser notification opens. FCM only accepts https, so
        // with a plain-http FRONTEND_URL (local work) no link is sent.
        'web_link' => rtrim((string) env('FRONTEND_URL', 'https://hywill.in'), '/').'/app/notifications',

        // Devices per queued send job, and parallel requests to FCM inside one.
        'batch_size' => 500,
        'concurrency' => 25,

        // Sends that FCM asked us to retry (rate limits, outages) are tried this
        // many times in all, waiting longer each time.
        'tries' => 3,
        'retry_after_seconds' => [60, 300],

        'queue' => env('PUSH_QUEUE', 'default'),

        // A scheduled announcement later than this is not sent at all.
        'late_minutes' => 120,

        // Announcements one administrator may create or send in a minute, from
        // the panel and the AI connector together.
        'sends_per_minute' => 10,

        // The same announcement again within this many minutes is a double click
        // or a retry, not a second one: it is not sent twice.
        'repeat_guard_minutes' => 5,

        // The daily quiz reminder goes out from the time set in the panel until
        // this much later, however late the scheduler wakes up; and the earliest
        // and latest time the panel accepts.
        'reminder_window_minutes' => 90,
        'reminder_earliest' => '07:00',
        'reminder_latest' => '21:00',

        // What an administrator may type.
        'title_max' => 65,
        'body_max' => 240,
    ],

];
