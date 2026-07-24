<?php

namespace App\Services\Leads;

/**
 * Tenant-safe mobile extraction and normalisation (P4C).
 * Rejects fees, years, OTPs and other non-phone digit spans.
 */
class LeadMobileNormalizer
{
    public function __construct(
        private readonly LeadIdentityResolver $identity,
    ) {}

    /**
     * @return array{raw: ?string, canonical: ?string, valid: bool, rejection: ?string}
     */
    public function extractFromMessage(string $message): array
    {
        $message = trim($message);
        if ($message === '') {
            return $this->empty();
        }

        if ($this->looksLikeFeeOrYearContext($message) && ! $this->hasExplicitPhoneCue($message)) {
            // Bare fee/year messages with no phone cue — do not scrape digits as mobile.
            if (! preg_match('/\b(?:mobile|phone|whatsapp|contact|call|number|num)\b/iu', $message)) {
                return $this->empty('not_phone_context');
            }
        }

        $candidates = $this->digitCandidates($message);

        foreach ($candidates as $candidate) {
            if ($this->isFeeLike($candidate, $message) || $this->isYearLike($candidate) || $this->isOtpLike($candidate)) {
                continue;
            }

            $canonical = $this->identity->normalizeMobile($candidate);
            if ($canonical === null) {
                // International E.164: keep leading + when present and length 10–15 digits.
                $digits = preg_replace('/\D+/', '', $candidate) ?? '';
                if (strlen($digits) >= 10 && strlen($digits) <= 15 && ! preg_match('/^[6-9]\d{9}$/', $digits)) {
                    if ($this->hasExplicitPhoneCue($message) || str_starts_with(trim($candidate), '+')) {
                        return [
                            'raw' => $candidate,
                            'canonical' => '+'.$digits,
                            'valid' => true,
                            'rejection' => null,
                        ];
                    }
                }

                continue;
            }

            return [
                'raw' => $candidate,
                'canonical' => $canonical,
                'valid' => true,
                'rejection' => null,
            ];
        }

        // Explicit phone cue with invalid digits → soft rejection for correction prompt.
        if ($this->hasExplicitPhoneCue($message) && preg_match('/\d{3,}/', $message)) {
            return [
                'raw' => null,
                'canonical' => null,
                'valid' => false,
                'rejection' => 'invalid_format',
            ];
        }

        return $this->empty();
    }

    public function mask(?string $mobile): string
    {
        $digits = preg_replace('/\D+/', '', (string) $mobile) ?? '';
        if (strlen($digits) < 4) {
            return '****';
        }

        return str_repeat('*', max(0, strlen($digits) - 4)).substr($digits, -4);
    }

    /**
     * @return list<string>
     */
    private function digitCandidates(string $message): array
    {
        $candidates = [];

        if (preg_match_all(
            '/(?:\+|00)?(?:91[\s\-]*)?(?:0[\s\-]*)?(?:\(?\d{2,5}\)?[\s\-]*)?\d[\d\s\-]{7,16}\d/',
            $message,
            $matches,
        )) {
            foreach ($matches[0] as $match) {
                $candidates[] = trim($match);
            }
        }

        $compact = preg_replace('/[\s\-\(\)]+/', '', $message) ?? $message;
        if (preg_match_all('/(?:\+91|91|0)?([6-9]\d{9})/', $compact, $compactMatches)) {
            foreach ($compactMatches[1] as $match) {
                $candidates[] = $match;
            }
        }

        return array_values(array_unique($candidates));
    }

    private function looksLikeFeeOrYearContext(string $message): bool
    {
        return (bool) preg_match(
            '/\b(fee|fees|₹|rs\.?|inr|tuition|cost|price|charges|year|intake|session|otp|application\s*(?:no|number|id)?)\b/iu',
            $message,
        );
    }

    private function hasExplicitPhoneCue(string $message): bool
    {
        return (bool) preg_match(
            '/\b(mobile|phone|whatsapp|contact\s*(?:me|number)?|call\s*me|number\s*is|num\s*is)\b/iu',
            $message,
        );
    }

    private function isFeeLike(string $candidate, string $message): bool
    {
        $digits = preg_replace('/\D+/', '', $candidate) ?? '';
        if ($digits === '') {
            return false;
        }

        // Amounts near fee keywords (including 5–7 digit tuition-like spans).
        if (preg_match('/(?:fee|fees|₹|rs\.?|inr|tuition|cost|price|charges).{0,24}'.preg_quote($digits, '/').'/iu', $message)) {
            return true;
        }

        if (preg_match('/'.preg_quote($digits, '/').'.{0,12}(?:fee|fees|₹|rs\.?|inr)/iu', $message)) {
            return true;
        }

        return false;
    }

    private function isYearLike(string $candidate): bool
    {
        $digits = preg_replace('/\D+/', '', $candidate) ?? '';

        return (bool) preg_match('/^(19|20)\d{2}$/', $digits);
    }

    private function isOtpLike(string $candidate): bool
    {
        $digits = preg_replace('/\D+/', '', $candidate) ?? '';

        return strlen($digits) >= 4 && strlen($digits) <= 6;
    }

    /**
     * @return array{raw: ?string, canonical: ?string, valid: bool, rejection: ?string}
     */
    private function empty(?string $rejection = null): array
    {
        return [
            'raw' => null,
            'canonical' => null,
            'valid' => false,
            'rejection' => $rejection,
        ];
    }
}
