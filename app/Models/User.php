<?php

namespace App\Models;

use App\Services\TaskService;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Jetstream\HasProfilePhoto;
use Laravel\Sanctum\HasApiTokens;
use Illuminate\Support\Str;


class User extends Authenticatable
{
    use HasApiTokens;
    use HasFactory;
    use HasProfilePhoto;
    use Notifiable;
    // use TwoFactorAuthenticatable;

    /**
     * Number of months a password remains valid before the user is required to change it.
     */
    public const PASSWORD_VALIDITY_MONTHS = 3;

    protected static function booted(): void
    {
        static::saved(fn () => TaskService::clearUsersCache());
        static::deleted(fn () => TaskService::clearUsersCache());
    }

    /**
     * The attributes that are mass assignable.
     *
     * @var string[]
     */
    protected $fillable = [
        'name',
        'email',
        'sector_id',
        'role_id',
        'phone',
        'birth_date',
        'avatar',
        'leave',
        'locale',
        'password',
        'password_changed_at',
        'telegram_token',
        'telegram_chat_id',
        'telegram_token_expires_at',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var array
     */
    protected $hidden = [
        'password',
        'remember_token',
        'two_factor_recovery_codes',
        'two_factor_secret',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array
     */
    protected $casts = [
        'email_verified_at' => 'datetime',
        'birth_date' => 'date',
        'telegram_token_expires_at' => 'datetime',
        'password_changed_at' => 'datetime',
    ];

    /**
     * Determine whether the user's password has expired and must be changed.
     */
    public function passwordExpired(): bool
    {
        if (is_null($this->password_changed_at)) {
            return true;
        }

        return $this->password_changed_at->lt(now()->subMonths(self::PASSWORD_VALIDITY_MONTHS));
    }

    /**
     * The accessors to append to the model's array form.
     *
     * @var array
     */
    protected $appends = [
        'profile_photo_url',
        'short_name'
    ];

    protected $dates = ['birth_date'];

    protected $with = ['role'];

    public function role(){
        return $this->belongsTo(Role::class);
    }

    public function tasks(){
        return $this->hasMany(Task::class);
    }

    public function digests(){
        return $this->hasMany(Digest::class);
    }

    public function mediaTasks($start, $end){
        return $this->tasks()->whereBetween('tasks.deadline', [$start, $end])->whereIn('tasks.type_id', [4,12]);
    }

    public function vacations(){
        return $this->hasMany(Vacation::class);
    }

    public function helpers(){
        return $this->belongsToMany(Task::class);
    }

    public function filterTasks($start, $end){
        return $this->tasks()->whereBetween('deadline', [$start, $end]);
    }

    public function overdueFilter($start, $end){
        return $this->tasks()->whereBetween('deadline', [$start, $end])->where('overdue', 1);
    }

    public function newFilter($start, $end){
        return $this->tasks()->whereBetween('deadline', [$start, $end])->where('overdue', 0)->where('status', 'Не прочитано');
    }

    public function confirmFilter($start, $end){
        return $this->tasks()->whereBetween('deadline', [$start, $end])->where('overdue', 0)->where('status', 'Ждет подтверждения');
    }

    public function priority_filterTasks($start, $end){
        return $this->tasks()->whereBetween('deadline', [$start, $end])->where('priority_id', '<>', 4);
    }

    public function priority_doneFilter($start, $end){
        return $this->tasks()->whereBetween('deadline', [$start, $end])->where('status', 'Выполнено')->where('priority_id', '<>', 4);
    }

    public function simple_priority_filterTasks($start, $end){
        return $this->tasks()->whereBetween('deadline', [$start, $end])->where('priority_id', 1);
    }

    public function simple_priority_doneFilter($start, $end){
        return $this->tasks()->whereBetween('deadline', [$start, $end])->whereIn('status', ['Выполнено', 'Ждет подтверждения'])->where('priority_id', 1);
    }

    public function mid_priority_filterTasks($start, $end){
        return $this->tasks()->whereBetween('deadline', [$start, $end])->where('priority_id', 2);
    }

    public function mid_priority_doneFilter($start, $end){
        return $this->tasks()->whereBetween('deadline', [$start, $end])->whereIn('status', ['Выполнено', 'Ждет подтверждения'])->where('priority_id', 2);
    }

    public function high_priority_filterTasks($start, $end){
        return $this->tasks()->whereBetween('deadline', [$start, $end])->where('priority_id', 3);
    }

    public function high_priority_doneFilter($start, $end){
        return $this->tasks()->whereBetween('deadline', [$start, $end])->whereIn('status', ['Выполнено', 'Ждет подтверждения'])->where('priority_id', 3);
    }

    public function very_high_priority_filterTasks($start, $end){
        return $this->tasks()->whereBetween('deadline', [$start, $end])->where('priority_id', 4);
    }

    public function very_high_priority_doneFilter($start, $end){
        return $this->tasks()->whereBetween('deadline', [$start, $end])->whereIn('status', ['Выполнено', 'Ждет подтверждения'])->where('priority_id', 4);
    }

    public function kpiFilter($start, $end, $category_id){
        return $this->tasks()->whereBetween('deadline', [$start, $end])->where('score_id', $category_id)->where('status', 'Выполнено')->sum('total');
    }

    public function kpiBoth(?string $startDate = null, ?string $endDate = null): array
    {
        $startDate = $startDate ?: date('Y-m-01');
        $endDate = $endDate ?: date('Y-m-t');

        $results = Task::where('user_id', $this->id)
            ->where('status', 'Выполнено')
            ->whereBetween('deadline', [$startDate, $endDate])
            ->whereNotNull('total')
            ->selectRaw('score_id, SUM(total) as cat_score')
            ->groupBy('score_id')
            ->pluck('cat_score', 'score_id');

        $limits = Scores::pluck('limit', 'id');

        $capped = 0;
        $uncapped = 0;
        foreach ($results as $scoreId => $catScore) {
            $uncapped += $catScore;
            $limit = $limits[$scoreId] ?? null;
            $capped += ($limit && $catScore > $limit) ? $limit : $catScore;
        }

        return ['kpi' => $capped, 'ovr_kpi' => $uncapped];
    }

    public function kpiCalculate(?string $startDate = null, ?string $endDate = null)
    {
        return $this->kpiBoth($startDate, $endDate)['kpi'];
    }

    public function ovrKpiCalculate(?string $startDate = null, ?string $endDate = null)
    {
        return $this->kpiBoth($startDate, $endDate)['ovr_kpi'];
    }

    public function overdueTasks(){
        return $this->tasks()->where('overdue', 1);
    }

    public function newTasks(){
        return $this->tasks()->where('overdue', 0)->where('status', 'Не прочитано');
    }

    public function doingTasks(){
        return $this->tasks()->where('overdue', 0)->where('status', 'Выполняется');
    }

    public function confirmTasks(){
        return $this->tasks()->where('overdue', 0)->where('status', 'Ждет подтверждения');
    }

    public function finishedTasks(){
        return $this->tasks()->where('overdue', 0)->where('status', 'Выполнено');
    }

    public function closedTasks(){
        return $this->tasks()->where('status', 'Выполнено');
    }

    public function sector(){
        return $this->belongsTo(Sector::class);
    }

    public function sentDirectMessages(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(DirectMessage::class, 'sender_id');
    }

    public function routeNotificationForTelegram(): ?int
    {
        return $this->telegram_chat_id;
    }

    public function isDirector(){
        return $this->role->name == "Директор";
    }

    public function isMailer(){
        return $this->role->name === "Заведующий канцелярии";
    }

    public function isHead(){
        return $this->role->name === "Заведующий сектором";
    }

    /**
     * Only the mailer registers correspondence, assigns executors and changes statuses.
     */
    public function canManageMails(): bool
    {
        return $this->isMailer();
    }

    public function canViewAllMails(): bool
    {
        return $this->isMailer() || $this->isDirector() || $this->isDeputy();
    }

    /**
     * Sidebar badge for edo.ijro.uz: open items the user can see, and whether any of them is overdue.
     *
     * @return array{count: int, overdue: bool}
     */
    public function mailBadge(): array
    {
        return once(function (): array {
            // The same documents as the inbox's opening list: everything for the mailer, their own
            // items for the director and deputies, and what visibleTo() allows for everyone else.
            $documents = MailDocument::query()
                ->visibleTo($this)
                ->when($this->canViewAllMails() && ! $this->canManageMails(), fn ($query) => $query
                    ->whereHas('items.executors', fn ($users) => $users->where('users.id', $this->id)));

            return [
                'count' => (clone $documents)->where(fn ($open) => $open
                    ->whereHas('deadlines', fn ($deadlines) => $deadlines->where('status', '!=', MailDeadline::STATUS_DONE))
                    ->orWhereDoesntHave('deadlines'))->count(),
                'overdue' => (clone $documents)->whereHas('deadlines', fn ($deadlines) => $deadlines->overdue())->exists(),
            ];
        });
    }

    /**
     * Active sector heads, optionally without branch heads ("Барча шўъба мудирлари" vs "…ва филиаллар").
     */
    public function scopeSectorHeads(\Illuminate\Database\Eloquent\Builder $query, bool $withBranches = true): \Illuminate\Database\Eloquent\Builder
    {
        return $query->where('leave', 0)
            ->whereHas('role', fn ($role) => $role->where('name', 'Заведующий сектором'))
            ->unless($withBranches, fn ($heads) => $heads->whereHas('sector', fn ($sector) => $sector->where('name', 'not like', '%филиал%')));
    }

    public function isHR(){
        return $this->role->name === "Специалист по работе с персоналом";
    }

    public function isDeputy(){
        return $this->role->name === "Заместитель директора";
    }

    public function isAccountant(){
        return $this->role->name === "Главный бухгалтер" || $this->role->name === "Бухгалтер";
    }

    /**
     * Whether the user downloads data about the whole organization (employees, attendance,
     * every sector's tasks and KPI): the director, deputies, HR and the accountants.
     */
    public function canExportOrganizationData(): bool
    {
        return $this->isDirector() || $this->isDeputy() || $this->isHR() || $this->isAccountant();
    }

    public function isEditor(){
        return $this->role->name === "Старший редактор" || $this->role->name === "Инженер по компыютерной верстке" || $this->role->name === "Редактор (Литературный)" || $this->role->name === "Редактор (Вэб)";
    }

    public function isResearcher(){
        return $this->role->name === "Главный научный сотрудник" || $this->role->name === "Ведущий научный сотрудник";
    }

    public function employee_name(){
        $name = Str::words($this->name, 2, '');
        return $name;
    }

    public function taskOwners(){
        return $this->whereIn('role_id', [1, 2, 14]);
    }

    /**
     * Two-letter avatar initials: surname and first name ("Ризаева Зиёда" → "РЗ").
     */
    public function initials(): string
    {
        $parts = preg_split('/\s+/u', trim((string) $this->name));

        return mb_strtoupper(mb_substr($parts[0] ?? '', 0, 1).mb_substr($parts[1] ?? '', 0, 1));
    }

    public function getShortNameAttribute(): string
    {
        if (!$this->name) {
            return '';
        }

        // Split by spaces
        $parts = preg_split('/\s+/', trim($this->name));

        $lastName = $parts[0] ?? '';
        $firstName = $parts[1] ?? '';

        $initial = $firstName
            ? mb_substr($firstName, 0, 1, 'UTF-8') . '.'
            : '';

        return trim($lastName . ' ' . $initial);
    }
}
