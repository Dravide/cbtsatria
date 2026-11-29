<?php

namespace App\Domain\Identity\Enums;

/**
 * Lima peran autentikasi: Admin, Operator, Guru, Siswa, dan Pengawas.
 * Kepanitiaan tidak menjadi role tersendiri (PRD §6.6).
 */
enum Role: string
{
    case Admin = 'admin';
    case Operator = 'operator';
    case Teacher = 'teacher';
    case Student = 'student';
    case Supervisor = 'supervisor';

    public function label(): string
    {
        return match ($this) {
            self::Admin => 'Admin',
            self::Operator => 'Operator',
            self::Teacher => 'Guru',
            self::Student => 'Siswa',
            self::Supervisor => 'Pengawas',
        };
    }

    /**
     * Tujuan setelah login.
     *
     * Redirect ditentukan peran, bukan dipilih di UI - wireframe plate 01:
     * "Role hanya menentukan halaman tujuan setelah autentikasi berhasil."
     */
    public function dashboardPath(): string
    {
        return match ($this) {
            self::Admin => '/admin',
            self::Operator => '/operator',
            self::Teacher => '/guru',
            self::Student => '/siswa',
            self::Supervisor => '/pengawas',
        };
    }

    public function isAdmin(): bool
    {
        return $this === self::Admin;
    }

    public function isOperator(): bool
    {
        return $this === self::Operator;
    }

    public function isAdminOrOperator(): bool
    {
        return $this === self::Admin || $this === self::Operator;
    }

    /** @return array<string, string> */
    public static function options(): array
    {
        $options = [];

        foreach (self::cases() as $case) {
            $options[$case->value] = $case->label();
        }

        return $options;
    }
}
