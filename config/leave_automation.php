<?php

return [
    // Development opt-in only. No privilege grants or implicit human actor selection.
    'enabled' => (bool) env('LEAVE_YEAR_TRANSITION_ENABLED', false),
    'first_year' => (int) env('LEAVE_YEAR_TRANSITION_FIRST_YEAR', 0),
    'actor_ids' => array_values(array_unique(array_filter(array_map('intval',
        explode(',', (string) env('LEAVE_YEAR_TRANSITION_ACTOR_IDS', ''))), fn (int $id): bool => $id > 0))),
];
