<?php
// The tracker answers with a Cloudflare challenge; TorrentMonitor must go through
// the configured solver (FlareSolverr / Byparr API, faked here).
final class CloudflareTest extends IntegrationTestCase
{
    public function testTopicIsUpdatedThroughTheSolver()
    {
        $this->loginToTracker();
        AppState::useQbittorrent();
        AppState::setSettings(array('flaresolverrUrl' => Env::SOLVER));
        Env::setTopic(201, 'За Cloudflare', '11-Мар-26 09:15', 1);
        $id = $this->trackTopic(201);
        Env::fake(array('rutracker' => array('cloudflare' => true)));

        Env::runEngine();

        $solved = Env::fakeRequests('/solver/v1');
        $this->assertNotEmpty($solved, 'solver was used');
        // the solver only opens pages; the login POST goes directly with the clearance cookie
        // (Byparr loses POST data, so the login must not depend on the solver's request.post)
        $commands = array_map(function ($r) { return json_decode($r['body'], true)['cmd']; }, $solved);
        $this->assertNotContains('request.post', $commands);
        $this->assertCount(1, $solved, 'one solution serves all requests of the run');
        $logins = Env::fakeRequests('/forum/login.php');
        $login = end($logins);
        $this->assertStringContainsString('cf_clearance=fake-clearance', $login['cookie']);
        $this->assertStringContainsString('FakeSolver', $login['userAgent']);

        $topic = AppState::topic($id);
        $this->assertSame('2026-03-11 09:15:00', $topic['timestamp']);
        $this->assertSame('За Cloudflare', $topic['name']);
        $this->assertTrue(Qbt::has(TorrentBuilder::infoHash(201, 1)));
        $this->assertNoWarnings();

        // the torrent itself is downloaded directly, with the clearance cookie and the solver's user agent
        $download = Env::fakeRequests('/forum/dl.php');
        $last = end($download);
        $this->assertStringContainsString('cf_clearance=fake-clearance', $last['cookie']);
        $this->assertStringContainsString('FakeSolver', $last['userAgent']);
    }

    // NNM-Club keeps its torrent files on a host of their own: the request for a file is answered with
    // a redirect there. What passed the challenge of the site has to go along, or the file is refused.
    public function testFileOnAnotherHostOfTheSiteIsDownloadedWithTheCookies()
    {
        AppState::useQbittorrent();
        AppState::setSettings(array('flaresolverrUrl' => Env::SOLVER));
        Env::fake(array('nnmclub' => array('topics' => array('311' => array('title' => 'Файл на другом хосте', 'date' => '21 Ноя 2026 10:00:05', 'revision' => 1)))));
        $added = Env::api('POST', 'torrents', array('json' => array('url' => 'https://nnmclub.to/forum/viewtopic.php?t=311')));
        $this->assertSame(201, $added['status'], $added['body']);
        Env::fake(array('nnmclub' => array('cloudflare' => true)));

        Env::runEngine();

        $files = array_values(array_filter(Env::fakeRequests('/download.php'), function ($r) { return $r['host'] == 'bulk.nnmclub.to'; }));
        $this->assertNotEmpty($files, 'the redirect to the host of the files is followed');
        $last = end($files);
        $this->assertStringContainsString('cf_clearance=fake-clearance', $last['cookie']);
        $this->assertStringContainsString('FakeSolver', $last['userAgent']);
        $this->assertSame('https://nnmclub.to/forum/viewtopic.php?t=311', $last['referer']);
        $this->assertTrue(Qbt::has(TorrentBuilder::infoHash(311, 1)));
        $this->assertNoWarnings();
        $this->assertCount(1, Env::fakeRequests('/solver/v1'), 'the challenge is solved once, for the site');
    }

    public function testWithoutSolverTheChallengeIsReported()
    {
        $this->loginToTracker();
        Env::setTopic(202, 'За Cloudflare', '11-Мар-26 09:15', 1);
        $id = $this->trackTopic(202);
        Env::fake(array('rutracker' => array('cloudflare' => true)));

        Env::runEngine();

        $this->assertNotEmpty(AppState::warnings());
        $this->assertSame('rutracker.org', AppState::warnings()[0]['where']);
        $this->assertFileDoesNotExist('/app/torrents/[rutracker.org]_202.torrent');
        $this->assertEmpty(Env::fakeRequests('/solver/v1'));
    }
}
