<?php

use YSiteKit\DeployedCommit;

beforeEach(function () {
    $this->git = sys_get_temp_dir().'/kit-git-'.uniqid();
    mkdir($this->git.'/refs/heads', recursive: true);
});

afterEach(fn () => exec('rm -rf '.escapeshellarg($this->git)));

it('reads the branch and its commit from .git without running git', function () {
    $hash = str_repeat('a1', 20);
    file_put_contents($this->git.'/HEAD', "ref: refs/heads/dev\n");
    file_put_contents($this->git.'/refs/heads/dev', $hash."\n");

    expect(DeployedCommit::read($this->git))
        ->toMatchArray(['hash' => $hash, 'branch' => 'dev'])
        ->and(DeployedCommit::read($this->git)['deployedAt'])->not->toBeNull();
});

it('finds a packed ref, and gives null without a usable HEAD', function () {
    $hash = str_repeat('b2', 20);
    file_put_contents($this->git.'/HEAD', "ref: refs/heads/master\n");
    file_put_contents($this->git.'/packed-refs', "# pack-refs\n{$hash} refs/heads/master\n");

    expect(DeployedCommit::read($this->git)['hash'])->toBe($hash);

    file_put_contents($this->git.'/HEAD', "nonsense\n");
    expect(DeployedCommit::read($this->git))->toBeNull()
        ->and(DeployedCommit::read($this->git.'/missing'))->toBeNull();
});

it('reads the subject and the commit time from a loose object, nothing of them from a packed ref', function () {
    $hash = str_repeat('ab', 20);
    mkdir($this->git.'/objects/ab', recursive: true);
    file_put_contents($this->git.'/HEAD', "ref: refs/heads/master\n");
    file_put_contents($this->git.'/refs/heads/master', "{$hash}\n");
    $body = "tree 1\nauthor A <a@b> 1700000000 +0100\ncommitter A <a@b> 1700000000 +0100\n\nRegistrations: bulk actions\n\nMore text.\n";
    file_put_contents($this->git.'/objects/ab/'.substr($hash, 2), gzcompress('commit '.strlen($body)."\0".$body));

    $commit = DeployedCommit::read($this->git);

    expect($commit['subject'])->toBe('Registrations: bulk actions')
        ->and($commit['committedAt']->getTimestamp())->toBe(1700000000);

    unlink($this->git.'/refs/heads/master');
    file_put_contents($this->git.'/packed-refs', "# pack-refs\n".str_repeat('cd', 20)." refs/heads/master\n");

    expect(DeployedCommit::read($this->git))->toMatchArray(['hash' => str_repeat('cd', 20), 'subject' => null, 'committedAt' => null]);
});
