<?php

declare(strict_types=1);

namespace app\tests\unit\advisories;

use app\tests\advisories\GitHubRepositoryAdvisories;
use PHPUnit\Framework\TestCase;

/**
 * The requests of tests/repository-advisories.php to GitHub's REST API,
 * with a transport that answers as the case says and records each request.
 */
class GitHubRepositoryAdvisoriesTest extends TestCase
{
    private const TOKEN = 'ghp_test0123456789abcdefghijklmnopqrstuv';

    /** @var list<array{url: string, headers: list<string>}> */
    private array $requests = [];

    /**
     * Regression: GitHub pages this endpoint by cursor and ignores ?page=,
     * so page 2 answered page 1 again: a repository with 100 advisories or
     * more (symfony/symfony) was read ten times over and stopped the check.
     * The next page is the one of the Link header, as GitHub answers it.
     */
    public function testTheAdvisoriesOfARepositoryAreReadPageByPage(): void
    {
        $next = 'https://api.github.com/repositories/458058/security-advisories?state=published&per_page=100&after=Y3Vyc29yOnYyOpHNDrs%3D';
        $first = array_fill(0, GitHubRepositoryAdvisories::PER_PAGE, ['ghsa_id' => 'GHSA-2222-3333-4444']);
        $client = $this->client([
            self::ok($first, ['link' => '<' . $next . '>; rel="next"']),
            self::ok([['ghsa_id' => 'GHSA-5555-6666-7777'], 'not an advisory'], ['link' => '<https://api.github.com/repositories/458058/security-advisories?state=published&per_page=100&before=Y3Vyc29y>; rel="prev"']),
        ]);

        $advisories = $client->of('symfony/symfony');

        $this->assertCount(GitHubRepositoryAdvisories::PER_PAGE + 1, $advisories);
        $this->assertSame([
            'https://api.github.com/repos/symfony/symfony/security-advisories?state=published&per_page=100',
            $next,
        ], array_column($this->requests, 'url'));
    }

    /** A full page without a next page is the last: GitHub says when there is more. */
    public function testAFullPageWithoutANextLinkIsTheLast(): void
    {
        $client = $this->client([self::ok(array_fill(0, GitHubRepositoryAdvisories::PER_PAGE, ['ghsa_id' => 'GHSA-2222-3333-4444']))]);

        $this->assertCount(GitHubRepositoryAdvisories::PER_PAGE, $client->of('a/b'));
        $this->assertCount(1, $this->requests);
    }

    /** A next page outside GitHub's API is never asked for: the token would go with it. */
    public function testANextPageOutsideTheApiStopsTheCheck(): void
    {
        $client = $this->client([self::ok([['ghsa_id' => 'GHSA-2222-3333-4444']], ['link' => '<https://example.com/steal>; rel="next"'])]);

        try {
            $client->of('a/b');
            $this->fail('a next page outside the API is no page');
        } catch (\RuntimeException $e) {
            $this->assertSame(sprintf(GitHubRepositoryAdvisories::NEXT_PAGE_REFUSED, 'a/b'), $e->getMessage());
        }
        $this->assertCount(1, $this->requests);
    }

    public function testTheTokenGoesOnlyIntoTheAuthorizationHeader(): void
    {
        $this->client([self::ok([])])->of('a/b');
        $this->client([self::ok([])], '')->of('a/b');

        $this->assertContains('Authorization: Bearer ' . self::TOKEN, $this->requests[0]['headers']);
        $this->assertContains('X-GitHub-Api-Version: 2022-11-28', $this->requests[0]['headers']);
        $this->assertSame([], preg_grep('/^Authorization:/', $this->requests[1]['headers']), 'no header without a token');
        $this->assertStringNotContainsString(self::TOKEN, $this->requests[0]['url']);
    }

    /**
     * Without a token GitHub answers 60 requests an hour: the message says
     * how to get past the limit, and never names the token.
     */
    /** A token with a blank or a control character would add header lines: it is refused before any request. */
    public function testATokenWithBlanksIsRefused(): void
    {
        foreach (["ghp_a\r\nX-Injected: 1", "unknown command\nghp_a", ' ghp_a'] as $token) {
            try {
                $this->client([], $token);
                $this->fail('refused: ' . json_encode($token));
            } catch (\InvalidArgumentException $e) {
                $this->assertSame(GitHubRepositoryAdvisories::TOKEN_REFUSED, $e->getMessage());
                $this->assertStringNotContainsString('ghp_a', $e->getMessage());
            }
        }
        $this->assertSame([], $this->requests);
    }

    public function testTheRateLimitSaysWhatToDo(): void
    {
        foreach ([
            ['status' => 403, 'headers' => ['x-ratelimit-remaining' => '0'], 'body' => '{"message":"API rate limit exceeded"}'],
            ['status' => 429, 'headers' => ['retry-after' => '60'], 'body' => ''],
        ] as $answer) {
            try {
                $this->client([$answer])->of('a/b');
                $this->fail('a rate limit is no answer');
            } catch (\RuntimeException $e) {
                $this->assertSame(sprintf(GitHubRepositoryAdvisories::RATE_LIMITED, 'a/b', $answer['status']), $e->getMessage());
                $this->assertStringNotContainsString(self::TOKEN, $e->getMessage());
            }
        }
    }

    /**
     * @return array<string, array{0: array{status: int, headers: array<string, string>, body: string}, 1: string}>
     */
    public static function failureProvider(): array
    {
        return [
            'a 403 that is no rate limit' => [['status' => 403, 'headers' => ['x-ratelimit-remaining' => '55'], 'body' => '{}'], sprintf(GitHubRepositoryAdvisories::UNEXPECTED_STATUS, 'a/b', 403)],
            'a repository that is gone' => [['status' => 404, 'headers' => [], 'body' => '{}'], sprintf(GitHubRepositoryAdvisories::UNEXPECTED_STATUS, 'a/b', 404)],
            'a server error' => [['status' => 502, 'headers' => [], 'body' => ''], sprintf(GitHubRepositoryAdvisories::UNEXPECTED_STATUS, 'a/b', 502)],
            'no JSON' => [self::answer(200, '<html>'), sprintf(GitHubRepositoryAdvisories::UNREADABLE_ANSWER, 'a/b')],
            'an object, no list' => [self::answer(200, '{"message":"x"}'), sprintf(GitHubRepositoryAdvisories::UNREADABLE_ANSWER, 'a/b')],
            'a redirect out of the API' => [
                ['status' => 301, 'headers' => ['location' => 'https://example.com/repos/a/b'], 'body' => ''],
                sprintf(GitHubRepositoryAdvisories::REDIRECT_REFUSED, 'a/b', GitHubRepositoryAdvisories::MAX_REDIRECTS),
            ],
            'a redirect to a host that only starts like the API' => [
                ['status' => 302, 'headers' => ['location' => 'https://api.github.com.example.com/x'], 'body' => ''],
                sprintf(GitHubRepositoryAdvisories::REDIRECT_REFUSED, 'a/b', GitHubRepositoryAdvisories::MAX_REDIRECTS),
            ],
            'a redirect without a location' => [
                ['status' => 307, 'headers' => [], 'body' => ''],
                sprintf(GitHubRepositoryAdvisories::REDIRECT_REFUSED, 'a/b', GitHubRepositoryAdvisories::MAX_REDIRECTS),
            ],
        ];
    }

    /**
     * Every answer but a list of advisories stops the check: a repository
     * whose advisories cannot be read is no repository without advisories.
     *
     * @param array{status: int, headers: array<string, string>, body: string} $answer
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('failureProvider')]
    public function testAnyOtherAnswerStopsTheCheck(array $answer, string $message): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage($message);

        $this->client([$answer])->of('a/b');
    }

    /** GitHub moves the API of a renamed repository (bestiejs/punycode.js): the check follows it, within the API. */
    public function testTheRedirectOfARenamedRepositoryIsFollowed(): void
    {
        $moved = 'https://api.github.com/repositories/1234/security-advisories?state=published&per_page=100';
        $client = $this->client([
            ['status' => 301, 'headers' => ['location' => $moved], 'body' => ''],
            self::ok([['ghsa_id' => 'GHSA-2222-3333-4444']]),
        ]);

        $this->assertCount(1, $client->of('bestiejs/punycode.js'));
        $this->assertSame($moved, $this->requests[1]['url']);
    }

    public function testEndlessRedirectsStopTheCheck(): void
    {
        $loop = ['status' => 301, 'headers' => ['location' => 'https://api.github.com/repositories/1/x'], 'body' => ''];
        $client = $this->client(array_fill(0, GitHubRepositoryAdvisories::MAX_REDIRECTS + 1, $loop));

        try {
            $client->of('a/b');
            $this->fail('a loop is no answer');
        } catch (\RuntimeException $e) {
            $this->assertSame(sprintf(GitHubRepositoryAdvisories::REDIRECT_REFUSED, 'a/b', GitHubRepositoryAdvisories::MAX_REDIRECTS), $e->getMessage());
        }
        $this->assertCount(GitHubRepositoryAdvisories::MAX_REDIRECTS + 1, $this->requests);
    }

    public function testMorePagesThanItReadsStopTheCheck(): void
    {
        $full = self::ok(array_fill(0, GitHubRepositoryAdvisories::PER_PAGE, ['ghsa_id' => 'GHSA-2222-3333-4444']), ['link' => '<https://api.github.com/repositories/1/security-advisories?after=x>; rel="next"']);

        $this->expectExceptionMessage(sprintf(GitHubRepositoryAdvisories::TOO_MANY_PAGES, 'a/b', GitHubRepositoryAdvisories::MAX_PAGES));

        $this->client(array_fill(0, GitHubRepositoryAdvisories::MAX_PAGES, $full))->of('a/b');
    }

    public function testTheVulnerabilitiesOfAReviewedAdvisoryAreItsRanges(): void
    {
        $vulnerability = ['package' => ['ecosystem' => 'composer', 'name' => 'phpunit/phpunit'], 'vulnerable_version_range' => '>= 10.0.0, < 10.5.62'];
        $client = $this->client([self::ok([['ghsa_id' => 'GHSA-vvj3-c3rp-c85p', 'type' => 'reviewed', 'vulnerabilities' => [$vulnerability]]])]);

        $this->assertSame([$vulnerability], $client->reviewed('GHSA-vvj3-c3rp-c85p'));
        $this->assertSame('https://api.github.com/advisories?type=reviewed&ghsa_id=GHSA-vvj3-c3rp-c85p', $this->requests[0]['url']);
    }

    /** An advisory of a monorepo concerns many packages: GitHub is asked once per advisory and run. */
    public function testEachReviewIsAskedOnce(): void
    {
        $vulnerability = ['package' => ['ecosystem' => 'composer', 'name' => 'symfony/yaml'], 'vulnerable_version_range' => '< 7.4.21'];
        $client = $this->client([
            self::ok([['ghsa_id' => 'GHSA-2222-3333-4444', 'type' => 'reviewed', 'vulnerabilities' => [$vulnerability]]]),
            self::ok([]),
        ]);

        $this->assertSame([$vulnerability], $client->reviewed('GHSA-2222-3333-4444'));
        $this->assertSame([$vulnerability], $client->reviewed('ghsa-2222-3333-4444'));
        $this->assertNull($client->reviewed('GHSA-5555-6666-7777'));
        $this->assertNull($client->reviewed('GHSA-5555-6666-7777'));
        $this->assertCount(2, $this->requests);
    }

    /**
     * Regression: GitHub answered the workflow token of the CI 403 for
     * GET /advisories/GHSA-9H5M-6MJ8-8R36, an advisory of egulias/EmailValidator
     * that GitHub had not reviewed (a token of a user got 404), and the check of
     * 0dd1ea9 did not complete. The review is asked of the list of GitHub's
     * database, which answers an empty list for an advisory it has not reviewed.
     */
    public function testRegressionTheReviewIsAskedOfTheListOfGitHubsDatabase(): void
    {
        $client = new GitHubRepositoryAdvisories(function (string $url): array {
            $this->requests[] = ['url' => $url, 'headers' => []];
            if (str_starts_with($url, GitHubRepositoryAdvisories::API . '/advisories/')) {
                return ['status' => 403, 'headers' => ['x-ratelimit-remaining' => '990'], 'body' => '{"message":"Resource not accessible by integration"}'];
            }

            return self::ok([]);
        }, self::TOKEN);

        $this->assertNull($client->reviewed('GHSA-9H5M-6MJ8-8R36'));
        $this->assertSame([GitHubRepositoryAdvisories::API . '/advisories?type=reviewed&ghsa_id=GHSA-9H5M-6MJ8-8R36'], array_column($this->requests, 'url'));
    }

    /** A list that holds another advisory is no answer to the question: GitHub did not filter it. */
    public function testAListOfOtherAdvisoriesStopsTheCheck(): void
    {
        $this->expectExceptionMessage(sprintf(GitHubRepositoryAdvisories::UNREADABLE_ANSWER, 'GHSA-2222-3333-4444'));

        $this->client([self::ok([['ghsa_id' => 'GHSA-5555-6666-7777', 'type' => 'reviewed', 'vulnerabilities' => []]])])->reviewed('GHSA-2222-3333-4444');
    }

    /** A review that cannot be asked stops the check, with what GitHub said, never the token. */
    public function testARefusedReviewSaysWhatGitHubSaid(): void
    {
        $client = $this->client([['status' => 403, 'headers' => [], 'body' => "{\"message\":\"Resource not\\naccessible by integration\"}"]]);
        try {
            $client->reviewed('GHSA-2222-3333-4444');
            $this->fail('a refused review is no answer');
        } catch (\RuntimeException $e) {
            $this->assertSame(
                sprintf(GitHubRepositoryAdvisories::UNEXPECTED_STATUS, 'GHSA-2222-3333-4444', 403)
                    . sprintf(GitHubRepositoryAdvisories::GITHUB_SAYS, 'Resource not accessible by integration'),
                $e->getMessage()
            );
            $this->assertStringNotContainsString(self::TOKEN, $e->getMessage());
        }
    }

    /** GitHub's message is cut and keeps no control character; an answer without one adds nothing. */
    public function testWhatGitHubSaidIsShortAndPlain(): void
    {
        foreach ([
            '{"message":"' . str_repeat('x', 300) . '"}' => sprintf(GitHubRepositoryAdvisories::GITHUB_SAYS, str_repeat('x', GitHubRepositoryAdvisories::MAX_MESSAGE)),
            '{"message":"a\u0007b\u001bc"}' => sprintf(GitHubRepositoryAdvisories::GITHUB_SAYS, 'a b c'),
            '{"message":42}' => '',
            '{"message":"   "}' => '',
            '<html>' => '',
        ] as $body => $says) {
            try {
                $this->client([['status' => 500, 'headers' => [], 'body' => $body]])->of('a/b');
                $this->fail('a server error is no answer');
            } catch (\RuntimeException $e) {
                $this->assertSame(sprintf(GitHubRepositoryAdvisories::UNEXPECTED_STATUS, 'a/b', 500) . $says, $e->getMessage(), $body);
            }
        }
    }

    public function testAnAdvisoryGitHubHasNotReviewedHasNoRanges(): void
    {
        $this->assertNull($this->client([self::ok([])])->reviewed('GHSA-9gpg-4h23-3w4q'));
        $this->assertNull($this->client([self::ok([['ghsa_id' => 'GHSA-9GPG-4H23-3W4Q', 'type' => 'unreviewed', 'vulnerabilities' => []]])])->reviewed('GHSA-9gpg-4h23-3w4q'));
    }

    /** An answer that is no list, or a list of something else, is no review. */
    public function testAnAnswerThatIsNoListOfAdvisoriesStopsTheCheck(): void
    {
        foreach (['{"ghsa_id":"GHSA-2222-3333-4444"}', '["GHSA-2222-3333-4444"]', '[{"type":"reviewed"}]'] as $body) {
            try {
                $this->client([self::answer(200, $body)])->reviewed('GHSA-2222-3333-4444');
                $this->fail($body . ' is no list of advisories');
            } catch (\RuntimeException $e) {
                $this->assertSame(sprintf(GitHubRepositoryAdvisories::UNREADABLE_ANSWER, 'GHSA-2222-3333-4444'), $e->getMessage(), $body);
            }
        }
    }

    /** An ID that is no GHSA ID never goes into a URL. */
    public function testAnIdThatIsNoGhsaIdIsNotAsked(): void
    {
        $this->assertNull($this->client([])->reviewed('GHSA-2222-3333-4444/../../user'));
        $this->assertNull($this->client([])->reviewed('GHSA WITHOUT ID'));
        $this->assertSame([], $this->requests);
    }

    public function testAReviewedAdvisoryWithoutVulnerabilitiesStopsTheCheck(): void
    {
        $this->expectExceptionMessage(sprintf(GitHubRepositoryAdvisories::UNREADABLE_ANSWER, 'GHSA-2222-3333-4444'));

        $this->client([self::answer(200, '[{"ghsa_id":"GHSA-2222-3333-4444","type":"reviewed","vulnerabilities":{"a":1}}]')])->reviewed('GHSA-2222-3333-4444');
    }

    /**
     * A client whose transport gives the answers in order, and fails the
     * test on a request more.
     *
     * @param list<array{status: int, headers: array<string, string>, body: string}> $answers
     */
    private function client(array $answers, string $token = self::TOKEN): GitHubRepositoryAdvisories
    {
        return new GitHubRepositoryAdvisories(function (string $url, array $headers) use (&$answers): array {
            $this->requests[] = ['url' => $url, 'headers' => $headers];
            $answer = array_shift($answers);
            $this->assertNotNull($answer, "no answer left for {$url}");

            return $answer;
        }, $token);
    }

    /**
     * @param list<mixed> $list
     * @param array<string, string> $headers
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    private static function ok(array $list, array $headers = []): array
    {
        return ['status' => 200, 'headers' => $headers, 'body' => (string)json_encode($list)];
    }

    /**
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    private static function answer(int $status, string $body): array
    {
        return ['status' => $status, 'headers' => [], 'body' => $body];
    }
}
