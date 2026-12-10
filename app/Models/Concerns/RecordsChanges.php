<?php

namespace App\Models\Concerns;

use App\Models\AuditLog;

/**
 * Writes an entry to the audit log whenever one of these records is added, changed or removed, keeping the old and
 * new value of each watched field and who made the change. The model lists its watched fields in `auditFields()`.
 */
trait RecordsChanges
{
    public static function bootRecordsChanges(): void
    {
        static::created(function (self $model): void {
            $changes = [];
            foreach ($model->auditFields() as $field) {
                $value = $model->getAttributes()[$field] ?? null;
                if ($value !== null && $value !== '' && $value !== 0 && $value !== '0') {
                    $changes[$field] = [null, $value];
                }
            }
            $model->writeAudit('created', $changes);
        });

        static::updated(function (self $model): void {
            $changes = [];
            foreach (array_intersect_key($model->getChanges(), array_flip($model->auditFields())) as $field => $new) {
                $changes[$field] = [$model->getRawOriginal($field), $new];
            }
            if ($changes !== []) {
                $model->writeAudit('updated', $changes);
            }
        });

        static::deleted(function (self $model): void {
            $changes = [];
            foreach ($model->auditFields() as $field) {
                $value = $model->getRawOriginal($field);
                if ($value !== null && $value !== '') {
                    $changes[$field] = [$value, null];
                }
            }
            $model->writeAudit('deleted', $changes);
        });
    }

    /**
     * @param  array<string, array{0: mixed, 1: mixed}>  $changes
     */
    protected function writeAudit(string $event, array $changes): void
    {
        if ($this->audits($event, $changes)) {
            AuditLog::write($this, $event, $changes, $this->auditEmployeeId(), $this->auditDate());
        }
    }

    /**
     * The fields whose changes are logged.
     *
     * @return list<string>
     */
    abstract public function auditFields(): array;

    /**
     * Whether this change gets an entry. A model can leave out changes the app makes on its own.
     *
     * @param  array<string, array{0: mixed, 1: mixed}>  $changes
     */
    protected function audits(string $event, array $changes): bool
    {
        return true;
    }

    protected function auditEmployeeId(): ?int
    {
        return $this->employee_id;
    }

    protected function auditDate(): ?string
    {
        return null;
    }
}
