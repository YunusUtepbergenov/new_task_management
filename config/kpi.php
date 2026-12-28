<?php

return [

    /*
    |--------------------------------------------------------------------------
    | 2026 Methodology Start
    |--------------------------------------------------------------------------
    |
    | The first deadline scored under the 2026 KPI methodology. Tasks due
    | earlier keep their old categories and were scored the old way.
    |
    */

    'start_date' => '2026-12-01',

    /*
    |--------------------------------------------------------------------------
    | Staff
    |--------------------------------------------------------------------------
    |
    | Roles whose monthly KPI is calculated, in the order a sector lists them:
    | the research staff, that is sector heads (2) and chief (3) and leading
    | (4) researchers, and the editorial staff of the journal "Экономическое
    | обозрение": the senior editor (18), the literary (16) and web (15)
    | editors and the layout engineer (17).
    |
    */

    'staff_role_ids' => [2, 3, 4, 18, 16, 15, 17],

    /*
    |--------------------------------------------------------------------------
    | Late Task Penalty
    |--------------------------------------------------------------------------
    |
    | Points a month takes for each task not done by its deadline.
    |
    */

    'late_penalty' => 10,

    /*
    |--------------------------------------------------------------------------
    | Deputy Penalty
    |--------------------------------------------------------------------------
    |
    | Points a deputy takes at the end of the month for a task that should
    | not have scored, such as one created after the work was already done.
    |
    */

    'deputy_penalty' => 10,

    /*
    |--------------------------------------------------------------------------
    | Category 12
    |--------------------------------------------------------------------------
    |
    | The most a deputy gives an employee in a month for especially important
    | assignments and complex tasks, scored once for all of them together.
    |
    */

    'special_score_max' => 50,

    /*
    |--------------------------------------------------------------------------
    | Bonus
    |--------------------------------------------------------------------------
    |
    | The monthly score that earns the full bonus, and that bonus in percent.
    | A lower score earns its share: 37 points of 100 earn 37% of the 50%.
    |
    */

    'full_bonus_score' => 100,

    'max_bonus_percent' => 50,

    /*
    |--------------------------------------------------------------------------
    | Show the Bonus
    |--------------------------------------------------------------------------
    |
    | Whether the KPI list and the KPI table show the bonus percent. Its
    | calculation is not final yet, so the column stays empty until it is.
    |
    */

    'show_bonus' => false,

];
