<?php
declare(strict_types=1);

/**
 * Calculate a withdrawal processing date using Kenyan working days.
 *
 * The request date itself is not counted. Saturdays, Sundays, and active
 * dates in kenya_public_holidays are excluded.
 *
 * The request's local Nairobi time is preserved on the resulting date.
 *
 * @throws InvalidArgumentException
 * @throws RuntimeException
 */
function av_withdrawal_calculate_due_at(
    mysqli $conn,
    ?DateTimeInterface $requestedAt = null,
    int $workingDays = 2
): DateTimeImmutable {
    if ($workingDays < 1 || $workingDays > 30) {
        throw new InvalidArgumentException('Working days must be between 1 and 30.');
    }

    $timezone = new DateTimeZone('Africa/Nairobi');

    $requestTime = $requestedAt === null
        ? new DateTimeImmutable('now', $timezone)
        : DateTimeImmutable::createFromInterface($requestedAt)->setTimezone($timezone);

    $firstDate = $requestTime->modify('+1 day')->format('Y-m-d');
    $lastDate = $requestTime->modify('+366 days')->format('Y-m-d');

    $stmt = $conn->prepare(
        "SELECT holiday_date
         FROM kenya_public_holidays
         WHERE is_active = 1
           AND holiday_date >= ?
           AND holiday_date <= ?"
    );

    if (!$stmt) {
        throw new RuntimeException(
            'Could not prepare public-holiday lookup: ' . $conn->error
        );
    }

    $stmt->bind_param('ss', $firstDate, $lastDate);

    if (!$stmt->execute()) {
        $error = $stmt->error;
        $stmt->close();
        throw new RuntimeException('Public-holiday lookup failed: ' . $error);
    }

    $stmt->bind_result($holidayDate);
    $holidays = [];

    while ($stmt->fetch()) {
        $holidays[$holidayDate] = true;
    }

    $stmt->close();

    $candidate = $requestTime;
    $counted = 0;

    for ($day = 0; $day < 366; $day++) {
        $candidate = $candidate->modify('+1 day');
        $date = $candidate->format('Y-m-d');
        $weekday = (int) $candidate->format('N');

        if ($weekday >= 6 || isset($holidays[$date])) {
            continue;
        }

        $counted++;

        if ($counted === $workingDays) {
            return $candidate;
        }
    }

    throw new RuntimeException(
        'Could not find enough working days within the scheduling range.'
    );
}
