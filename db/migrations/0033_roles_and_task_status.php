<?php
/** The framework's role directory and task statuses (ADR 0061).
 *  appointments: role_key (RoleDirectory::ROLES), deliverables, review_on.
 *  collab_tasks: cancelled_at, cancel_reason (a task withdrawn is kept, done = 2).
 *  Never edit once it has run — fix forward with a new number. */
declare(strict_types=1);

return ['up' => static function (PDO $main, PDO $ngv, string $driver): void {
    $add = static function (string $table, array $cols) use ($main): void {
        if (!Database::tableExists($table)) return;   // the class's ensure() makes it with the columns
        foreach ($cols as $c => $decl) if (!Database::columnExists($table, $c)) Database::execSchema($main, "ALTER TABLE $table ADD COLUMN $c $decl");
    };
    $add('appointments', ['role_key' => "VARCHAR(40) NOT NULL DEFAULT ''", 'deliverables' => "VARCHAR(1000) NOT NULL DEFAULT ''", 'review_on' => "VARCHAR(10) NOT NULL DEFAULT ''"]);
    $add('collab_tasks', ['cancelled_at' => "VARCHAR(32) NOT NULL DEFAULT ''", 'cancel_reason' => "VARCHAR(300) NOT NULL DEFAULT ''"]);
}];
