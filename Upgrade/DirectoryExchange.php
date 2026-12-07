<?php

namespace Modules\McpServer\Upgrade;

/** Linux renameat2(RENAME_EXCHANGE): neither directory name is ever absent. */
final class DirectoryExchange
{
    public static function swap(string $left, string $right, $lockHandle = null, $trafficHandle = null): void
    {
        if (is_link($left) || is_link($right) || !is_dir($left) || !is_dir($right)) {
            throw new UpgradeException('Atomic exchange requires two concrete directories.');
        }
        if (!function_exists('proc_open')) {
            throw new UpgradeException('Atomic upgrades require proc_open and Python 3 on Linux; use a manual upgrade on this host.');
        }
        $script = <<<'PY'
import ctypes, os, sys
libc = ctypes.CDLL(None, use_errno=True)
exchange = getattr(libc, 'renameat2', None)
if exchange is None:
    sys.exit('renameat2 is unavailable; use a manual upgrade')
exchange.argtypes = [ctypes.c_int, ctypes.c_char_p, ctypes.c_int, ctypes.c_char_p, ctypes.c_uint]
exchange.restype = ctypes.c_int
if exchange(-100, os.fsencode(sys.argv[1]), -100, os.fsencode(sys.argv[2]), 2):
    sys.exit(os.strerror(ctypes.get_errno()))
PY;
        $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        if (is_resource($lockHandle)) { $descriptors[3] = $lockHandle; }
        if (is_resource($trafficHandle)) { $descriptors[4] = $trafficHandle; }
        $process = @proc_open(['python3', '-I', '-c', $script, $left, $right], $descriptors, $pipes);
        if (!is_resource($process)) { throw new UpgradeException('Cannot start the atomic directory exchange helper.'); }
        fclose($pipes[0]);
        $output = stream_get_contents($pipes[1]); fclose($pipes[1]);
        $error = stream_get_contents($pipes[2]); fclose($pipes[2]);
        if (0 !== proc_close($process)) {
            throw new UpgradeException('Atomic directory exchange failed: '.trim((string) $error.(string) $output).'. Live names were not removed.');
        }
        clearstatcache();
    }
}
