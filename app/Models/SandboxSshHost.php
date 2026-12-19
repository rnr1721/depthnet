<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A machine reached over SSH that serves as a sandbox ("ssh:<name>").
 *
 * @property int         $id
 * @property string      $name
 * @property string|null $description
 * @property string      $host
 * @property int         $port
 * @property string      $username
 * @property string      $private_key  decrypted by the cast; stored encrypted with APP_KEY
 * @property string      $public_key
 * @property string      $host_keys    pinned "type base64" lines
 * @property string|null $home
 * @property bool        $enabled
 * @property array|null  $last_check
 */
class SandboxSshHost extends Model
{
    public const ID_PREFIX = 'ssh:';

    /** Sandbox names: short slugs, safe in ids, file names and ssh aliases. */
    public const NAME_PATTERN = '/^[a-z0-9][a-z0-9-]{0,39}$/';

    /** Hostname, IPv4 or bracket-less IPv6 — never starting with "-", so ssh can't read it as an option. */
    public const HOST_PATTERN = '/^(?!-)[A-Za-z0-9.:-]{1,253}$/';

    /** POSIX-ish user names. */
    public const USER_PATTERN = '/^[a-z_][a-z0-9_.-]{0,31}$/';

    protected $table = 'sandbox_ssh_hosts';

    protected $fillable = [
        'name', 'description', 'host', 'port', 'username',
        'private_key', 'public_key', 'host_keys', 'home', 'enabled',
        'last_check', 'last_check_at',
    ];

    protected $hidden = ['private_key'];

    protected $casts = [
        'port'          => 'integer',
        'private_key'   => 'encrypted',
        'enabled'       => 'boolean',
        'last_check'    => 'array',
        'last_check_at' => 'datetime',
    ];

    public function sandboxId(): string
    {
        return self::ID_PREFIX . $this->name;
    }

    public function target(): string
    {
        return $this->username . '@' . $this->host . ($this->port !== 22 ? ':' . $this->port : '');
    }

    public static function nameFromId(string $sandboxId): ?string
    {
        if (!str_starts_with($sandboxId, self::ID_PREFIX)) {
            return null;
        }

        $name = substr($sandboxId, strlen(self::ID_PREFIX));

        return preg_match(self::NAME_PATTERN, $name) ? $name : null;
    }
}
