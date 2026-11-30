<?php

namespace App\Support;

use App\Models\TransactionDetail;
use Carbon\CarbonInterface;

final class SessionClock
{
    // The countdown turns amber at or below this many seconds.
    public const WARNING_SECONDS = 300;

    /**
     * Minutes and seconds. Minutes keep counting past 59 (90 minutes = 90:00).
     */
    public static function clock(int $seconds): string
    {
        $seconds = abs($seconds);

        return sprintf('%02d:%02d', intdiv($seconds, 60), $seconds % 60);
    }

    /**
     * What to show for a service in progress, as of $now.
     * Tones: normal, warn (last 5 minutes), late (time is up or over), none (no countdown).
     *
     * @return array{text: string, tone: string}
     */
    public static function describe(TransactionDetail $detail, CarbonInterface $now): array
    {
        $remaining = $detail->remainingSeconds($now);

        // No fixed duration, so there is nothing to count down: show elapsed time.
        if ($remaining === null) {
            if (! $detail->started_at) {
                return ['text' => '—', 'tone' => 'none'];
            }

            $elapsed = max(0, $now->getTimestamp() - $detail->started_at->getTimestamp());

            return ['text' => 'Running '.self::clock($elapsed), 'tone' => 'none'];
        }

        if ($remaining < 0) {
            return ['text' => 'Overdue by '.self::clock($remaining), 'tone' => 'late'];
        }

        if ($remaining === 0) {
            return ['text' => 'Time is up', 'tone' => 'late'];
        }

        return [
            'text' => self::clock($remaining).' left',
            'tone' => $remaining <= self::WARNING_SECONDS ? 'warn' : 'normal',
        ];
    }

    /**
     * A short sentence about how long a completed service really took, compared
     * with the duration saved on its line.
     */
    public static function completionNote(TransactionDetail $detail): string
    {
        if (! $detail->started_at || ! $detail->ended_at) {
            return '';
        }

        $actual = max(0, $detail->ended_at->getTimestamp() - $detail->started_at->getTimestamp());
        $note = 'Took '.self::minutesText((int) round($actual / 60)).'.';

        if (! $detail->hasTimer()) {
            return $note;
        }

        $delta = $actual - ($detail->duration * 60);

        // Within a minute of the plan counts as on time.
        if (abs($delta) < 60) {
            return $note.' Right on the planned '.self::minutesText($detail->duration).'.';
        }

        $difference = self::minutesText((int) round(abs($delta) / 60));

        return $note.' '.$difference.($delta < 0 ? ' earlier than planned.' : ' later than planned.');
    }

    private static function minutesText(int $minutes): string
    {
        return $minutes === 1 ? '1 minute' : "{$minutes} minutes";
    }
}