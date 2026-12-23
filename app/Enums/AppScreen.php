<?php

declare(strict_types=1);

namespace App\Enums;

use App\Enums\Concerns\HasEnumHelpers;

/**
 * The app's screens, as far as blocking screenshots goes: an administrator picks
 * which of these cannot be captured (System -> Settings -> Screenshots).
 *
 * The app maps each of its pages to one of these keys and ignores a key it does
 * not know, so a case may be added here first - but a released one must never be
 * renamed: phones already out there would stop blocking that screen.
 */
enum AppScreen: string
{
    use HasEnumHelpers;

    case Questions = 'questions';
    case Quizzes = 'quizzes';
    case Home = 'home';
    case Journey = 'journey';
    case Leaderboards = 'leaderboards';
    case Progress = 'progress';
    case Rewards = 'rewards';
    case Profile = 'profile';
    case Subscription = 'subscription';
    case HelpDesk = 'help_desk';
    case Notifications = 'notifications';
    case Tutorial = 'tutorial';
    case Login = 'login';
    case Registration = 'registration';

    public function label(): string
    {
        return match ($this) {
            self::Questions => 'Questions (answering any quiz)',
            self::Quizzes => 'Quiz lists, passages and practice',
            self::Home => 'Home',
            self::Journey => 'Journey map',
            self::Leaderboards => 'Leaderboard',
            self::Progress => 'Progress',
            self::Rewards => 'Badges and rewards',
            self::Profile => 'Profile',
            self::Subscription => 'Plans and payment',
            self::HelpDesk => 'Help desk',
            self::Notifications => 'Notifications',
            self::Tutorial => 'Tutorial',
            self::Login => 'Login and password reset',
            self::Registration => 'Registration',
        };
    }
}
