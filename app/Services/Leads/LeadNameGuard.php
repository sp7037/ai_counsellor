<?php

namespace App\Services\Leads;

class LeadNameGuard
{
    /** @var list<string> */
    private const WEAK_KEYWORDS = [
        'mbbs', 'bds', 'neet', 'abroad', 'planning', 'qualified', 'budget', 'targeting',
        'guide', 'suggestion', 'counsellor', 'counselor', 'visitor', 'student', 'parent',
        'question', 'help', 'interested', 'looking', 'want', 'need', 'please', 'can you',
        'could you', 'tell me', 'what', 'how', 'when', 'where', 'which', 'about',
        'fee', 'fees', 'hi', 'hello', 'hey', 'yes', 'yeah', 'ok', 'okay', 'thanks', 'thank',
        'sir', 'madam', 'course', 'admission', 'mobile', 'phone', 'email',
    ];

    /** @var list<string> */
    private const PLACEHOLDER_NAMES = [
        'unknown', 'visitor', 'open to suggestions', 'targeting',
    ];

    public function extractFromMessage(string $message, bool $allowBareNameReply = false): ?string
    {
        $message = trim($message);

        if ($message === '') {
            return null;
        }

        // English explicit forms.
        if (preg_match('/\b(?:my name is|name is)\s+([\p{L}][\p{L}\s\'.-]+?)(?:\s+and\s+(?:my\s+)?(?:mobile|phone|email|number)\b|[.,;]|$)/iu', $message, $matches)) {
            return $this->normalizeCandidate($matches[1]);
        }

        if (preg_match('/\bthis is\s+([\p{L}][\p{L}\s\'.-]+?)(?:\s+and\s+|\s+from\s+|[.,;]|$)/iu', $message, $matches)) {
            return $this->normalizeCandidate($matches[1]);
        }

        if (preg_match('/\bi am\s+([\p{L}][\p{L}\s\'.-]+?)(?:\s+and\s+|\s+from\s+|[.,;]|$)/iu', $message, $matches)) {
            return $this->normalizeCandidate($matches[1]);
        }

        // Roman Hindi / Hinglish.
        if (preg_match('/\bmera\s+naam\s+([\p{L}][\p{L}\s\'.-]+?)(?:\s+hai)?\b/iu', $message, $matches)) {
            return $this->normalizeCandidate($matches[1]);
        }

        if (preg_match('/\bnaam\s+([\p{L}][\p{L}\s\'.-]{1,40}?)(?:\s+hai)?\b/iu', $message, $matches)) {
            return $this->normalizeCandidate($matches[1]);
        }

        if (preg_match('/\b(?:main|mein)\s+([\p{L}][\p{L}\s\'.-]+?)\s+(?:hoon|hun|hu)\b/iu', $message, $matches)) {
            return $this->normalizeCandidate($matches[1]);
        }

        if (preg_match('/\b([\p{L}][\p{L}\s\'.-]{1,40}?)\s+naam\s+hai\b/iu', $message, $matches)) {
            return $this->normalizeCandidate($matches[1]);
        }

        // Leading personal name before a comma/question (e.g. "Salauddin, CMS ED fee?").
        if (preg_match('/^([\p{L}][\p{L}\s\'.-]{1,40}?)\s*[,:-]\s+.+/u', $message, $matches)) {
            $leading = $this->normalizeCandidate($matches[1]);
            if ($leading !== null) {
                return $leading;
            }
        }

        if ($allowBareNameReply) {
            return $this->extractBareNameOnlyReply($message);
        }

        return null;
    }

    /**
     * Capture short name-only replies when the active capture field is full_name
     * (documented P4C behaviour), e.g. "Salauddin" or "Rahul Sharma".
     */
    public function extractBareNameOnlyReply(string $message): ?string
    {
        $message = trim($message);
        if ($message === '') {
            return null;
        }

        // Reject messages that look like questions or multi-clause answers.
        if (preg_match('/[?؟]/u', $message)) {
            return null;
        }
        if (preg_match('/\b(?:fee|fees|cost|price|course|admission|mobile|phone|email|city|buy|book|handbook)\b/iu', $message)) {
            return null;
        }

        $words = preg_split('/\s+/u', $message) ?: [];
        if (count($words) < 1 || count($words) > 3) {
            return null;
        }

        return $this->normalizeCandidate($message);
    }

    public function normalizeCandidate(string $name): ?string
    {
        $name = trim(preg_replace('/\s+/u', ' ', $name) ?? $name);
        $name = trim($name, " \t\n\r\0\x0B'\".,;");

        if ($name === '') {
            return null;
        }

        return $this->isValidPersonName($name) ? $name : null;
    }

    public function isValidPersonName(?string $name): bool
    {
        if ($name === null) {
            return false;
        }

        $name = trim($name);

        if ($name === '' || mb_strlen($name) > 50) {
            return false;
        }

        if (preg_match('/\d/', $name)) {
            return false;
        }

        $wordCount = count(preg_split('/\s+/u', $name) ?: []);
        if ($wordCount > 5) {
            return false;
        }

        $lower = mb_strtolower($name);

        if (in_array($lower, self::PLACEHOLDER_NAMES, true)) {
            return false;
        }

        foreach (self::WEAK_KEYWORDS as $keyword) {
            if (str_contains($lower, $keyword)) {
                return false;
            }
        }

        // Allow Unicode letters (Indian and international names) while remaining conservative.
        if (! preg_match("/^[\p{L}][\p{L}\s'.-]+$/u", $name)) {
            return false;
        }

        return true;
    }

    public function isWeakLeadName(?string $name): bool
    {
        if ($name === null) {
            return true;
        }

        $name = trim($name);

        if ($name === '') {
            return true;
        }

        $lower = strtolower($name);

        if (in_array($lower, self::PLACEHOLDER_NAMES, true)) {
            return true;
        }

        return ! $this->isValidPersonName($name);
    }

    public function shouldReplaceExistingName(?string $existing, ?string $incoming): bool
    {
        if (! $this->isValidPersonName($incoming)) {
            return false;
        }

        return $this->isWeakLeadName($existing);
    }

    public function storedName(?string $candidate): string
    {
        return $this->isValidPersonName($candidate) ? trim((string) $candidate) : 'Visitor';
    }

    public function contactLabel(?string $name, ?string $mobile, ?string $email): string
    {
        if ($this->isValidPersonName($name)) {
            return trim((string) $name);
        }

        if (filled($mobile)) {
            return (string) $mobile;
        }

        if (filled($email)) {
            return (string) $email;
        }

        return 'Visitor';
    }
}
