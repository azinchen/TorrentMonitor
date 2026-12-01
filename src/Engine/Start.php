<?php
namespace TorrentMonitor\Engine;

use TorrentMonitor\App;
use TorrentMonitor\Data\Journal;
use TorrentMonitor\Data\State;
use TorrentMonitor\Notify\Notifications;

// The start of TorrentMonitor. It has no process that lives between the checks, so "started" is
// what a check can see: the server, or the container the program lives in, has been started since
// the check before. The first check after that says so, once.
// Known on Linux only (the /proc file system); elsewhere nothing is said.
final class Start
{
    // What tells one start from another: the boot of the system and the moment its first process
    // began. In a container the first process is the container's own, so a restart of the container
    // is a start too. NULL when the system does not tell.
    public static function id(): ?string
    {
        $boot = trim((string)@file_get_contents('/proc/sys/kernel/random/boot_id'));
        $ticks = self::ticks((string)@file_get_contents('/proc/1/stat'));
        return $boot === '' || $ticks === NULL ? NULL : $boot.':'.$ticks;
    }

    // When process 1 began, in clock ticks since the boot: the 22nd field of /proc/1/stat. The name
    // of the process, the second field, may hold spaces and brackets: the fields are counted after it.
    public static function ticks(string $stat): ?int
    {
        $end = strrpos($stat, ')');
        if ($end === FALSE)
            return NULL;
        $fields = preg_split('/\s+/', trim(substr($stat, $end + 1)));
        return isset($fields[19]) && ctype_digit($fields[19]) ? (int)$fields[19] : NULL;
    }

    // The moment of the start by the server's clock, NULL if unknown
    public static function time(): ?int
    {
        $ticks = self::ticks((string)@file_get_contents('/proc/1/stat'));
        $uptime = (float)@file_get_contents('/proc/uptime');
        if ($ticks === NULL || $uptime <= 0)
            return NULL;
        //a tick is 1/100 of a second on every Linux in use
        return (int)round(time() - ($uptime - $ticks / 100));
    }

    // Called by a check: notices a new start, writes it to the journal and tells the system
    // notifier. The very first check has nothing to compare with and only remembers what it sees.
    public static function notice(): bool
    {
        $id = self::id();
        if ($id === NULL)
            return FALSE;
        $before = State::startId();
        if ($before === $id)
            return FALSE;
        State::setStartId($id);
        if ($before === '')
            return FALSE;
        $time = self::time();
        $text = 'TorrentMonitor '.App::versionLabel().' запущен: сервер или контейнер начал работу'.($time !== NULL ? ' '.date('Y-m-d H:i:s', $time) : '').'.';
        Journal::add('run', $text);
        Notifications::started($text);
        return TRUE;
    }
}
