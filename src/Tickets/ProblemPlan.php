<?php

namespace GlpiPlugin\Backupinfo\Tickets;

/**
 * When an Incident becomes a Problem (0.6.0-rc13, user ruling 2026-12-10): $count more failures of
 * its job within $hours after the failure that opened it (the last of its opening failures). The
 * Incident is linked to its Computer's open plugin Problem, or to a new one; several Incidents of
 * one Computer in one sync share the new Problem. Incidents without opening failures (those of
 * 0.6.0-rc10, one per failed run) never raise a Problem. Pure.
 */
final class ProblemPlan
{
    /**
     * @param list<array{tickets_id: int, computers_id: int, opened: string, later: list<string>, problems_id: int}> $incidents
     *        opened: start of the failure that opened the Incident ('' without one); later: starts of its other failures after it
     * @param array<int, int> $openProblems Computer => its open plugin Problem
     * @return array{open: array<int, list<int>>, link: list<array{0: int, 1: int}>}
     */
    public static function plan(array $incidents, array $openProblems, int $count, int $hours): array
    {
        $out  = ['open' => [], 'link' => []];
        $span = max(1, $hours) * 3600;
        foreach ($incidents as $i) {
            $opened = $i['opened'] === '' ? false : strtotime($i['opened']);
            if ((int) $i['problems_id'] > 0 || $opened === false) {
                continue;
            }
            $soon = array_filter($i['later'], static function (string $t) use ($opened, $span): bool {
                $at = strtotime($t);
                return $at !== false && $at > $opened && $at - $opened <= $span;
            });
            if (count($soon) < max(1, $count)) {
                continue;
            }
            $c = (int) $i['computers_id'];
            if (isset($openProblems[$c])) {
                $out['link'][] = [(int) $openProblems[$c], (int) $i['tickets_id']];
            } else {
                $out['open'][$c][] = (int) $i['tickets_id'];
            }
        }
        return $out;
    }
}
