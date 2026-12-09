<?php

declare(strict_types=1);

namespace app\tests\advisories;

/**
 * Reads from GitHub's REST API the published security advisories of a
 * repository (GET /repos/{owner}/{repo}/security-advisories, page by page as
 * the Link header of each answer names the next: GitHub pages them by cursor
 * and ignores ?page=)
 * and the version ranges GitHub gave an advisory it reviewed (GET
 * /advisories?type=reviewed&ghsa_id=…, a list of GitHub's database: GET
 * /advisories/{ghsa_id} answered the workflow token of the CI 403 for an
 * advisory GitHub had not reviewed, where a user's token got 404).
 *
 * Without a token GitHub answers 60 requests an hour from one address, fewer
 * than the lock has repositories: the lint suite hands over GITHUB_TOKEN, or
 * the token of the GitHub CLI (bin/tests-lint.sh). The token goes to
 * api.github.com only, and never into a message.
 */
final class GitHubRepositoryAdvisories
{
    /** GitHub's REST API. */
    public const API = 'https://api.github.com';

    /** Advisories per page, GitHub's most. */
    public const PER_PAGE = 100;

    /** At most this many pages of one repository: more means an answer this check does not understand. */
    public const MAX_PAGES = 10;

    /** At most this many redirects of one request: GitHub moves a renamed repository's API once. */
    public const MAX_REDIRECTS = 3;

    /** GitHub refused for its rate limit. */
    public const RATE_LIMITED = '%s: GitHub refused the request for its rate limit (HTTP %d). Without a token it answers 60 requests an hour: set GITHUB_TOKEN, or sign in with the GitHub CLI (gh auth login), and run the suite again.';

    /** Any other answer than 200; GITHUB_SAYS follows when GitHub's answer has a message. */
    public const UNEXPECTED_STATUS = '%s: GitHub answered HTTP %d.';

    /** GitHub's message of such an answer, at most MAX_MESSAGE characters, without control characters. */
    public const GITHUB_SAYS = ' GitHub says: "%s"';

    /** The most characters of GitHub's message that a failure quotes. */
    public const MAX_MESSAGE = 200;

    /** An answer that is not what was asked for. */
    public const UNREADABLE_ANSWER = '%s: GitHub\'s answer cannot be read.';

    /** A redirect that leaves GitHub's API, or one too many. */
    public const REDIRECT_REFUSED = '%s: GitHub redirected the request out of its API, or more than %d times.';

    /** A next page outside GitHub's API. */
    public const NEXT_PAGE_REFUSED = '%s: GitHub named a next page outside its API.';

    /** More pages than MAX_PAGES. */
    public const TOO_MANY_PAGES = '%s: more than %d pages of repository advisories.';

    /** A token with a blank or a control character, such as a command's message before it. */
    public const TOKEN_REFUSED = 'GITHUB_TOKEN holds a blank or a control character: set it to the token alone.';

    /** What an advisory's ID looks like. */
    public const GHSA_ID = '/^GHSA(-[23456789cfghjmpqrvwx]{4}){3}$/i';

    /** @var callable(string, list<string>): array{status: int, headers: array<string, string>, body: string} */
    private $transport;

    /** @var array<string, list<array<mixed>>|null> the reviews asked, by GHSA ID in upper case */
    private array $reviews = [];

    /**
     * @param callable(string, list<string>): array{status: int, headers: array<string, string>, body: string} $transport
     *        sends a GET to the URL with the headers; header names in lower case
     * @throws \InvalidArgumentException for a token with a blank or a control character
     */
    public function __construct(
        callable $transport,
        #[\SensitiveParameter]
        private readonly string $token = ''
    ) {
        if (preg_match('/[\s[:cntrl:]]/', $token) === 1) {
            throw new \InvalidArgumentException(self::TOKEN_REFUSED);
        }
        $this->transport = $transport;
    }

    /**
     * The published advisories of an owner/repository.
     *
     * @return list<array<mixed>>
     * @throws \RuntimeException when GitHub does not answer with them
     */
    public function of(string $repository): array
    {
        $advisories = [];
        $url = sprintf('%s/repos/%s/security-advisories?state=published&per_page=%d', self::API, $repository, self::PER_PAGE);
        for ($page = 1; $page <= self::MAX_PAGES; $page++) {
            $answer = $this->get($repository, $url);
            $batch = $this->decoded($repository, $answer);
            if (!array_is_list($batch)) {
                throw new \RuntimeException(sprintf(self::UNREADABLE_ANSWER, $repository));
            }
            array_push($advisories, ...array_values(array_filter($batch, 'is_array')));
            $next = self::nextPage($answer['headers']['link'] ?? '');
            if ($next === null) {
                return $advisories;
            }
            if (!str_starts_with($next, self::API . '/')) {
                throw new \RuntimeException(sprintf(self::NEXT_PAGE_REFUSED, $repository));
            }
            $url = $next;
        }

        throw new \RuntimeException(sprintf(self::TOO_MANY_PAGES, $repository, self::MAX_PAGES));
    }

    /**
     * The vulnerabilities, with their version ranges, that GitHub gave the
     * advisory when it reviewed it; null while GitHub has not reviewed it.
     * Each advisory is asked once.
     *
     * @return list<array<mixed>>|null
     * @throws \RuntimeException when GitHub does not answer
     */
    public function reviewed(string $ghsaId): ?array
    {
        if (preg_match(self::GHSA_ID, $ghsaId) !== 1) {
            return null;
        }
        $key = strtoupper($ghsaId);
        if (!array_key_exists($key, $this->reviews)) {
            $this->reviews[$key] = $this->review($ghsaId);
        }

        return $this->reviews[$key];
    }

    /**
     * Asks GitHub for the review of an advisory.
     *
     * @return list<array<mixed>>|null
     */
    private function review(string $ghsaId): ?array
    {
        $found = $this->decoded($ghsaId, $this->get($ghsaId, self::API . '/advisories?type=reviewed&ghsa_id=' . $ghsaId));
        if (!array_is_list($found)) {
            throw new \RuntimeException(sprintf(self::UNREADABLE_ANSWER, $ghsaId));
        }
        foreach ($found as $advisory) {
            if (!is_array($advisory) || strcasecmp((string)($advisory['ghsa_id'] ?? ''), $ghsaId) !== 0) {
                throw new \RuntimeException(sprintf(self::UNREADABLE_ANSWER, $ghsaId));
            }
        }
        $advisory = $found[0] ?? null;
        if (!is_array($advisory) || ($advisory['type'] ?? null) !== 'reviewed') {
            return null;
        }
        $vulnerabilities = $advisory['vulnerabilities'] ?? null;
        if (!is_array($vulnerabilities) || !array_is_list($vulnerabilities)) {
            throw new \RuntimeException(sprintf(self::UNREADABLE_ANSWER, $ghsaId));
        }

        return array_values(array_filter($vulnerabilities, 'is_array'));
    }

    /**
     * The decoded JSON of an answer of 200.
     *
     * @param array{status: int, headers: array<string, string>, body: string} $answer
     * @return array<mixed>
     */
    private function decoded(string $label, array $answer): array
    {
        $status = $answer['status'];
        if (($status === 403 || $status === 429)
            && (($answer['headers']['x-ratelimit-remaining'] ?? '') === '0' || isset($answer['headers']['retry-after']))) {
            throw new \RuntimeException(sprintf(self::RATE_LIMITED, $label, $status));
        }
        if ($status !== 200) {
            throw new \RuntimeException(sprintf(self::UNEXPECTED_STATUS, $label, $status) . self::githubSays($answer['body']));
        }
        $decoded = json_decode($answer['body'], true);
        if (!is_array($decoded)) {
            throw new \RuntimeException(sprintf(self::UNREADABLE_ANSWER, $label));
        }

        return $decoded;
    }

    /** GITHUB_SAYS with the message of GitHub's answer; '' when it has none. */
    private static function githubSays(string $body): string
    {
        $decoded = json_decode($body, true);
        $message = is_array($decoded) && is_string($decoded['message'] ?? null) ? $decoded['message'] : '';
        $message = trim((string)preg_replace('/[[:cntrl:]]+/', ' ', mb_substr($message, 0, self::MAX_MESSAGE)));

        return $message === '' ? '' : sprintf(self::GITHUB_SAYS, $message);
    }

    /** The URL of rel="next" in a Link header; null when there is none. */
    private static function nextPage(string $link): ?string
    {
        return preg_match('/<([^<>]+)>\s*;\s*rel="next"/', $link, $match) === 1 ? $match[1] : null;
    }

    /**
     * Sends the GET and follows GitHub's redirects of a renamed or moved
     * repository (301, 302, 307, 308), only within its API.
     *
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    private function get(string $label, string $url): array
    {
        for ($redirects = 0; $redirects <= self::MAX_REDIRECTS; $redirects++) {
            $answer = ($this->transport)($url, $this->headers());
            if (!in_array($answer['status'], [301, 302, 307, 308], true)) {
                return $answer;
            }
            $url = $answer['headers']['location'] ?? '';
            if (!str_starts_with($url, self::API . '/')) {
                break;
            }
        }

        throw new \RuntimeException(sprintf(self::REDIRECT_REFUSED, $label, self::MAX_REDIRECTS));
    }

    /**
     * @return list<string>
     */
    private function headers(): array
    {
        $headers = [
            'Accept: application/vnd.github+json',
            'X-GitHub-Api-Version: 2022-11-28',
            'User-Agent: ansilume-tests',
        ];
        if ($this->token !== '') {
            $headers[] = 'Authorization: Bearer ' . $this->token;
        }

        return $headers;
    }
}
