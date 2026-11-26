<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Creator of tasks assigned to sector heads
    |--------------------------------------------------------------------------
    |
    | When a task goes to a sector head, the deputy director below is recorded
    | as its creator, so that deputy receives the "submitted" notification and
    | is the one who can score it (see TaskPolicy::evaluate). Change it when
    | that deputy leaves, then run `php artisan config:cache`.
    |
    */

    'head_tasks_creator_id' => (int) env('HEAD_TASKS_CREATOR_ID', 114),

];
