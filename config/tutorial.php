<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Tutorial
|--------------------------------------------------------------------------
| The Tutorial screen, served by GET /api/v1/tutorial and drawn by both apps.
| Written for children: short sentences, one idea in each. When a feature
| changes, change its words here - neither app needs a release.
|
| `key` is stable: the apps use it to pick the icon the feature already wears in
| the app. `emoji` is the fallback for a topic they have no icon for.
*/

return [
    [
        'key' => 'start',
        'emoji' => '👋',
        'title' => ['ml' => 'തുടങ്ങാം', 'en' => 'Getting started'],
        'steps' => [
            'ml' => [
                'ഹോം സ്ക്രീനിൽ നിന്നാണ് എല്ലാം തുടങ്ങുന്നത്.',
                'താഴെയുള്ള ബട്ടണുകൾ അമർത്തി മറ്റു പേജുകളിലേക്ക് പോകാം.',
                'ഒരു ക്വിസ് തിരഞ്ഞെടുത്ത് "Start Now" അമർത്തൂ. കളി തുടങ്ങി!',
            ],
            'en' => [
                'Everything starts from the Home screen.',
                'Tap the buttons at the bottom to visit other pages.',
                'Pick a quiz and tap "Start Now". You are playing!',
            ],
        ],
    ],
    [
        'key' => 'answering',
        'emoji' => '✏️',
        'title' => ['ml' => 'ഉത്തരം നൽകുന്നത് എങ്ങനെ?', 'en' => 'How to answer'],
        'steps' => [
            'ml' => [
                'ഒരു സമയം ഒരു ചോദ്യം മാത്രം വരും. നന്നായി വായിക്കൂ.',
                'ശരിയെന്ന് തോന്നുന്ന ഉത്തരം തൊടൂ.',
                'ശരിയായാൽ പോയിന്റ് കിട്ടും. ആദ്യ തവണ ശരിയാക്കിയാൽ കൂടുതൽ പോയിന്റ്!',
                'തെറ്റിയാലും വിഷമിക്കേണ്ട. ആ ചോദ്യം പിന്നീട് വീണ്ടും വരും.',
            ],
            'en' => [
                'You get one question at a time. Read it carefully.',
                'Tap the answer you think is right.',
                'A right answer earns points. Right on the first try earns the most!',
                'Got it wrong? Do not worry. That question comes back later.',
            ],
        ],
    ],
    [
        'key' => 'daily_quiz',
        'emoji' => '📅',
        'title' => ['ml' => 'ഡെയ്‌ലി ക്വിസ്', 'en' => 'Daily Quiz'],
        'steps' => [
            'ml' => [
                'എല്ലാ ദിവസവും 5 പുതിയ ചോദ്യങ്ങൾ. എല്ലാവർക്കും സൗജന്യം.',
                'ഓരോ ചോദ്യത്തിനും ഒരു അവസരം മാത്രം. ശരിയായാൽ ഇരട്ടി പോയിന്റ്!',
                'അഞ്ചും കഴിഞ്ഞാൽ അടുത്ത ക്വിസിന് എത്ര സമയം ബാക്കിയുണ്ടെന്ന് ക്ലോക്ക് കാണിക്കും.',
                'രാത്രി 12 മണിക്ക് പുതിയ 5 ചോദ്യങ്ങൾ വരും.',
            ],
            'en' => [
                'Five new questions every day. Free for everyone.',
                'You get one try at each. A right answer earns double points!',
                'After all five, a clock shows how long until the next quiz.',
                'Five new questions open at 12 midnight.',
            ],
        ],
    ],
    [
        'key' => 'random_quiz',
        'emoji' => '🎲',
        'title' => ['ml' => 'റാൻഡം ക്വിസ്', 'en' => 'Random Quiz'],
        'steps' => [
            'ml' => [
                'എല്ലാ വിഷയങ്ങളിൽ നിന്നുമുള്ള ചോദ്യങ്ങൾ കലർന്നു വരും.',
                'ഓരോ 5 ചോദ്യം കഴിയുമ്പോഴും എത്ര ശരിയായി എന്ന് കാണാം.',
            ],
            'en' => [
                'A mix of questions from every subject.',
                'After every 5 questions you see how many you got right.',
            ],
        ],
    ],
    [
        'key' => 'timed_quiz',
        'emoji' => '⏱️',
        'title' => ['ml' => 'ടൈംഡ് ക്വിസ്', 'en' => 'Timed Quiz'],
        'steps' => [
            'ml' => [
                'ഒരു മിനിറ്റിൽ 5 ചോദ്യങ്ങൾ. വേഗം ഉത്തരം പറയൂ!',
                'തുടങ്ങുന്നതിനു മുൻപ് വിഷയം, പരീക്ഷ, ചോദ്യത്തിന്റെ തരം എന്നിവ തിരഞ്ഞെടുക്കാം.',
                'ഒന്നും തിരഞ്ഞെടുത്തില്ലെങ്കിൽ എല്ലാം കലർന്നു വരും.',
            ],
            'en' => [
                'Five questions in one minute. Be quick!',
                'Before you start, you can pick a subject, an exam and a kind of question.',
                'Pick nothing and you get a mix of everything.',
            ],
        ],
    ],
    [
        'key' => 'more_quizzes',
        'emoji' => '🎮',
        'title' => ['ml' => 'മറ്റു ക്വിസുകൾ', 'en' => 'More quizzes'],
        'steps' => [
            'ml' => [
                'ഫോട്ടോ ക്വിസ്: ചിത്രം നോക്കി ഉത്തരം പറയൂ.',
                'വായിച്ച് ഉത്തരം പറയാം: ആദ്യം ഭാഗം വായിക്കൂ, പിന്നെ ഉത്തരം നൽകൂ.',
                'കണ്ട് ഉത്തരം പറയാം: ആദ്യം വീഡിയോ കാണൂ, പിന്നെ ഉത്തരം നൽകൂ.',
                'ഒരു വിഷയം മാത്രം പഠിക്കണോ? Quizzes പേജിൽ ആ വിഷയം തൊടൂ.',
            ],
            'en' => [
                'Photo Quiz: look at the picture and answer.',
                'Read & quiz: read the passage first, then answer.',
                'Watch & quiz: watch the video first, then answer.',
                'Want just one subject? Tap it on the Quizzes page.',
            ],
        ],
    ],
    [
        'key' => 'smart_revision',
        'emoji' => '🧠',
        'title' => ['ml' => 'സ്മാർട്ട് റിവിഷൻ', 'en' => 'Smart Revision'],
        'steps' => [
            'ml' => [
                'തെറ്റിയ ചോദ്യങ്ങളെല്ലാം ഇവിടെ ഉണ്ടാകും.',
                'അവ വീണ്ടും ചെയ്ത് ശരിയാക്കൂ. അപ്പോൾ ഈ പെട്ടി ഒഴിയും!',
            ],
            'en' => [
                'Every question you got wrong waits here.',
                'Try them again and get them right to empty the box!',
            ],
        ],
    ],
    [
        'key' => 'journey',
        'emoji' => '🗺️',
        'title' => ['ml' => 'ജേർണിയും ലെവലുകളും', 'en' => 'Journey and levels'],
        'steps' => [
            'ml' => [
                'ശരിയായ ഉത്തരത്തിന് പോയിന്റ് കിട്ടും. പോയിന്റ് കൂടുമ്പോൾ ലെവൽ ഉയരും.',
                'നിങ്ങൾ എവിടെ എത്തി എന്ന് Journey മാപ്പിൽ കാണാം.',
                'കഴിഞ്ഞ ലെവൽ തൊട്ടാൽ അത് വീണ്ടും കളിക്കാം.',
            ],
            'en' => [
                'Right answers earn points. More points take you to the next level.',
                'The Journey map shows how far you have come.',
                'Tap a finished level to play it again.',
            ],
        ],
    ],
    [
        'key' => 'rewards',
        'emoji' => '🎁',
        'title' => ['ml' => 'സമ്മാനങ്ങളും ബാഡ്ജുകളും', 'en' => 'Rewards and badges'],
        'steps' => [
            'ml' => [
                'നന്നായി കളിക്കുമ്പോൾ ബാഡ്ജുകൾ കിട്ടും.',
                'ലെവൽ 15 കഴിഞ്ഞാൽ സൂപ്പർ ഹീറോ, റേസിംഗ് കാർ പോലുള്ള പ്രത്യേക ബാഡ്ജുകൾ നേടാം.',
                'ഓരോന്നിനും വേണ്ട സ്കോർ Rewards പേജിൽ കാണാം. സ്കോർ എത്തിയാൽ ബാഡ്ജ് തുറക്കും!',
            ],
            'en' => [
                'Play well and you earn badges.',
                'After level 15 you can win special ones, like Super Hero and Racing Car.',
                'The Rewards page shows the score each one needs. Reach it and the badge unlocks!',
            ],
        ],
    ],
    [
        'key' => 'progress',
        'emoji' => '📊',
        'title' => ['ml' => 'എന്റെ പുരോഗതി', 'en' => 'My progress'],
        'steps' => [
            'ml' => [
                'എത്ര ചോദ്യം ചെയ്തു, എത്ര ശരിയായി എന്ന് ഇവിടെ കാണാം.',
                'ഓരോ വിഷയത്തിലും എത്ര ശതമാനം ശരിയായി എന്നും എത്ര സ്കോർ കിട്ടി എന്നും കാണാം.',
                'ശതമാനം കുറഞ്ഞ വിഷയം കൂടുതൽ പരിശീലിക്കൂ.',
            ],
            'en' => [
                'See how many questions you answered and how many were right.',
                'See your percentage and your score in every subject.',
                'Practise more in the subjects with a low percentage.',
            ],
        ],
    ],
    [
        'key' => 'ranks',
        'emoji' => '🏆',
        'title' => ['ml' => 'റാങ്കുകൾ', 'en' => 'Ranks'],
        'steps' => [
            'ml' => [
                'കൂടുതൽ പോയിന്റ് നേടിയവരുടെ പട്ടികയാണിത്.',
                'സ്കൂൾ, ജില്ല, സംസ്ഥാനം എന്നിങ്ങനെ പട്ടിക മാറ്റി നോക്കാം.',
            ],
            'en' => [
                'This is the list of students with the most points.',
                'Switch between your school, your district and the whole state.',
            ],
        ],
    ],
    [
        'key' => 'plan',
        'emoji' => '💳',
        'title' => ['ml' => 'എന്റെ പ്ലാൻ', 'en' => 'Your plan'],
        'steps' => [
            'ml' => [
                'പ്ലാൻ തീരാൻ എത്ര ദിവസവും സമയവും ബാക്കിയുണ്ടെന്ന് ഇവിടെ കാണാം.',
                'പൂട്ടിന്റെ ചിത്രമുള്ള ക്വിസുകൾ തുറക്കാൻ പ്ലാൻ വേണം. അത് രക്ഷിതാവിനോട് പറയൂ.',
                'പ്ലാൻ തീർന്നാലും നേടിയ പോയിന്റുകൾ നഷ്ടമാകില്ല.',
            ],
            'en' => [
                'See how many days and hours are left on your plan.',
                'Quizzes with a lock need a plan. Ask your parent about it.',
                'You never lose your points, even when a plan ends.',
            ],
        ],
    ],
    [
        'key' => 'profile',
        'emoji' => '🙂',
        'title' => ['ml' => 'എന്റെ പ്രൊഫൈൽ', 'en' => 'Your profile'],
        'steps' => [
            'ml' => [
                'നിങ്ങളുടെ പേര്, ക്ലാസ്, സ്കൂൾ എന്നിവ ഇവിടെ കാണാം, മാറ്റാം.',
                'സ്കൂൾ ചേർത്താൽ സ്കൂൾ റാങ്കിലും നിങ്ങൾ വരും.',
            ],
            'en' => [
                'See and change your name, class and school here.',
                'Add your school to appear on the school rank list.',
            ],
        ],
    ],
];
