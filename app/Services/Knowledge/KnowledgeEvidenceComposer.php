<?php

namespace App\Services\Knowledge;

/**
 * Composes generic clarification / partial / location replies.
 * Never invents fees, cities, or institution names.
 */
class KnowledgeEvidenceComposer
{
    /**
     * Compose a fee answer from published structured fee variants for one course.
     * Never invents amounts; never mixes another course's fees.
     *
     * @param  list<array<string, mixed>>  $fees
     */
    public function composeFeeAnswer(
        string $entityLabel,
        array $fees,
        string $languageStyle,
    ): string {
        $roman = $languageStyle === 'roman_hindi';
        $entityLabel = trim($entityLabel) !== '' ? trim($entityLabel) : ($roman ? 'is programme' : 'this programme');

        if ($fees === []) {
            return $roman
                ? $entityLabel.' ke liye abhi koi published fee detail available nahi hai.'
                : 'No published fee details are currently available for '.$entityLabel.'.';
        }

        if (count($fees) === 1) {
            $fee = $fees[0];
            $amount = (string) ($fee['amount_formatted'] ?? '');
            $variant = trim((string) ($fee['variant_label'] ?? $fee['label'] ?? ''));
            $basis = $this->billingBasisLabel((string) ($fee['billing_basis'] ?? 'unspecified'), $roman);

            if ($roman) {
                $line = $entityLabel.' ki fee '.$amount;
                if ($basis !== '') {
                    $line .= ' ('.$basis.')';
                }
                $line .= ' hai';
                if ($variant !== '') {
                    $line .= ' — '.$variant;
                }
                $line .= '.';

                return $line;
            }

            $line = 'The fee for '.$entityLabel.' is '.$amount;
            if ($basis !== '') {
                $line .= ' ('.$basis.')';
            }
            if ($variant !== '') {
                $line .= ' for '.$variant;
            }
            $line .= '.';

            return $line;
        }

        if ($roman) {
            $lines = [$entityLabel.' programme ke '.count($fees).' fee options available hain.'];
            foreach ($fees as $fee) {
                $variant = trim((string) ($fee['variant_label'] ?? $fee['label'] ?? 'Option'));
                $amount = (string) ($fee['amount_formatted'] ?? '');
                $basis = $this->billingBasisLabel((string) ($fee['billing_basis'] ?? 'unspecified'), true);
                $line = $variant.' ki '.$basis.' fee '.$amount.' hai.';
                $lines[] = $line;
            }

            return implode(' ', $lines);
        }

        $lines = [$entityLabel.' has '.count($fees).' published fee options.'];
        foreach ($fees as $fee) {
            $variant = trim((string) ($fee['variant_label'] ?? $fee['label'] ?? 'Option'));
            $amount = (string) ($fee['amount_formatted'] ?? '');
            $basis = $this->billingBasisLabel((string) ($fee['billing_basis'] ?? 'unspecified'), false);
            $lines[] = $variant.': '.$amount.($basis !== '' ? ' ('.$basis.')' : '').'.';
        }

        return implode(' ', $lines);
    }

    private function billingBasisLabel(string $basis, bool $roman): string
    {
        return match (strtolower($basis)) {
            'total' => $roman ? 'total' : 'total',
            'per_year', 'per year' => $roman ? 'per year' : 'per year',
            'per_semester', 'per semester' => $roman ? 'per semester' : 'per semester',
            default => '',
        };
    }

    /**
     * @param  array<string, string>  $foundByIntent  intent => short evidence excerpt
     * @param  list<string>  $missingIntents
     */
    public function composePartialAnswer(
        array $foundByIntent,
        array $missingIntents,
        ?string $entity,
        ?string $location,
        string $languageStyle,
    ): string {
        $roman = $languageStyle === 'roman_hindi';
        $lines = [];

        $subject = $this->subjectLabel($entity, $location, $roman);

        if ($foundByIntent !== []) {
            $lines[] = $roman
                ? 'Jo verified details mil sake, woh yeh hain'.($subject !== '' ? ' ('.$subject.')' : '').':'
                : 'Here is what I can confirm from verified details'.($subject !== '' ? ' for '.$subject : '').':';

            foreach ($foundByIntent as $intent => $excerpt) {
                $excerpt = trim((string) $excerpt);
                if ($excerpt === '') {
                    continue;
                }
                $label = $this->intentLabel((string) $intent, $roman);
                $lines[] = '• '.$label.': '.$excerpt;
            }
        }

        if ($missingIntents !== []) {
            $missingLabels = array_map(
                fn (string $intent): string => $this->intentLabel($intent, $roman),
                $missingIntents,
            );
            $joined = implode(', ', $missingLabels);
            $lines[] = $roman
                ? 'In topics ke liye verified details abhi chat mein available nahi hain: '.$joined.'.'
                : 'I do not yet have verified details in chat for: '.$joined.'.';
        }

        if ($lines === []) {
            return $roman
                ? 'Is sawal ke liye verified details abhi available nahi hain. Kurs ya topic clear karein taaki main check kar sakun.'
                : 'I do not have verified details for this question yet. Please share the course or topic so I can check.';
        }

        $lines[] = $roman
            ? 'Kya aap kisi specific topic ke bare mein aur poochna chahenge?'
            : 'Would you like to ask about another specific topic?';

        return implode("\n\n", $lines);
    }

    public function composeClarification(
        ?string $type,
        ?string $entity,
        ?string $location,
        string $languageStyle,
    ): string {
        $roman = $languageStyle === 'roman_hindi';
        $type = $type !== null && $type !== '' ? $type : 'course';

        return match ($type) {
            'location' => $roman
                ? ($entity
                    ? 'Aap '.$entity.' kis location / centre ke bare mein pooch rahe hain?'
                    : 'Aap kis location ya centre ke bare mein jaanna chahte hain?')
                : ($entity
                    ? 'Which location or centre are you asking about for '.$entity.'?'
                    : 'Which location or centre are you asking about?'),
            'course_or_location' => $roman
                ? 'Please course ka naam aur location / centre batayein taaki main verified details check kar sakun.'
                : 'Please share the course name and the location or centre so I can check verified details.',
            'course' => $roman
                ? ($location
                    ? 'Aap '.$location.' ke liye kaunsa course / programme pooch rahe hain?'
                    : 'Aap kaunsa course ya programme ke bare mein pooch rahe hain?')
                : ($location
                    ? 'Which course or programme are you asking about for '.$location.'?'
                    : 'Which course or programme are you asking about?'),
            'unresolved_entity' => $roman
                ? 'Mujhe ye abbreviation / short name samajh nahi aayi. Poora course ya programme ka naam likhein.'
                : 'I could not match that abbreviation to a configured course. Please share the full course or programme name.',
            default => $roman
                ? 'Thoda clarify karein — course ya location batayein taaki main sahi details de sakun.'
                : 'Please clarify the course or location so I can share the right verified details.',
        };
    }

    /**
     * @param  array<string, mixed>|null  $deliveryKnowledge
     */
    public function composeLocationAnswer(
        string $case,
        ?string $entity,
        ?string $location,
        ?array $deliveryKnowledge,
        string $languageStyle,
    ): string {
        $roman = $languageStyle === 'roman_hindi';
        $entityLabel = $entity !== null && trim($entity) !== '' ? trim($entity) : null;
        $locationLabel = $location !== null && trim($location) !== '' ? trim($location) : null;
        $deliveryNote = $this->deliveryNote($deliveryKnowledge);

        return match ($case) {
            'verified_centre' => $this->verifiedCentreReply($entityLabel, $locationLabel, $deliveryNote, $roman),
            'online_only' => $roman
                ? ($locationLabel
                    ? ($entityLabel ? $entityLabel.' ke liye ' : '').$locationLabel.' mein verified physical centre listing abhi available nahi hai. Verified study mode online / remote delivery batata hai.'
                    : 'Verified physical centre listing available nahi hai. Verified study mode online / remote delivery batata hai.')
                : ($locationLabel
                    ? 'I do not currently have a verified physical centre listing for '.$locationLabel.($entityLabel ? ' for '.$entityLabel : '').'. Verified course details describe online or remote delivery.'
                    : 'I do not currently have a verified physical centre listing. Verified course details describe online or remote delivery.'),
            'incomplete_inventory' => $roman
                ? ($locationLabel
                    ? 'Mere paas '.$locationLabel.' ke liye verified centre listing abhi available nahi hai.'
                    : 'Mere paas is city ke liye verified centre listing abhi available nahi hai.')
                : ($locationLabel
                    ? 'I do not currently have a verified centre listing for '.$locationLabel.'.'
                    : 'I do not currently have a verified centre listing for this city.'),
            'missing_course' => $roman
                ? 'Location check karne se pehle course / programme clarify karein.'
                : 'Please clarify the course or programme before I check location details.',
            'delivery_unverified' => $roman
                ? ($entityLabel
                    ? $entityLabel.($locationLabel ? ' — '.$locationLabel : '').' ke delivery mode ke verified details available nahi hain.'
                    : 'Is request ke delivery mode ke verified details available nahi hain.')
                : ($entityLabel
                    ? 'I do not have verified delivery-mode details for '.$entityLabel.($locationLabel ? ' in '.$locationLabel : '').'.'
                    : 'I do not have verified delivery-mode details for this request.'),
            'admission_online_not_study' => $roman
                ? ($entityLabel
                    ? 'Admission / registration online ho sakti hai, lekin iska matlab yeh nahi ki '.$entityLabel.' ki padhai online confirmed hai.'
                    : 'Admission / registration online ho sakti hai, lekin iska matlab study mode online confirmed nahi hai.')
                : ($entityLabel
                    ? 'Admission or registration may be available online, but that does not confirm that '.$entityLabel.' study delivery is online.'
                    : 'Admission or registration may be available online, but that does not confirm that study delivery is online.'),
            default => $roman
                ? 'Is location sawal ke liye verified details available nahi hain.'
                : 'I do not have verified details for this location question.',
        };
    }

    private function verifiedCentreReply(
        ?string $entity,
        ?string $location,
        ?string $deliveryNote,
        bool $roman,
    ): string {
        $parts = [];

        if ($roman) {
            if ($entity && $location) {
                $parts[] = $entity.' ke liye '.$location.' par verified centre / location details available hain.';
            } elseif ($location) {
                $parts[] = $location.' ke liye verified centre / location details available hain.';
            } elseif ($entity) {
                $parts[] = $entity.' ke liye verified centre details available hain.';
            } else {
                $parts[] = 'Verified centre / location details available hain.';
            }
        } else {
            if ($entity && $location) {
                $parts[] = 'Verified centre or location details are available for '.$entity.' in '.$location.'.';
            } elseif ($location) {
                $parts[] = 'Verified centre or location details are available for '.$location.'.';
            } elseif ($entity) {
                $parts[] = 'Verified centre details are available for '.$entity.'.';
            } else {
                $parts[] = 'Verified centre or location details are available.';
            }
        }

        if ($deliveryNote !== null) {
            $parts[] = $deliveryNote;
        }

        return implode(' ', $parts);
    }

    /**
     * @param  array<string, mixed>|null  $deliveryKnowledge
     */
    private function deliveryNote(?array $deliveryKnowledge): ?string
    {
        if ($deliveryKnowledge === null) {
            return null;
        }

        $excerpt = trim((string) ($deliveryKnowledge['excerpt'] ?? $deliveryKnowledge['body'] ?? ''));
        if ($excerpt === '') {
            return null;
        }

        // Pass through only a short verified excerpt — never invent.
        return mb_strlen($excerpt) > 280 ? mb_substr($excerpt, 0, 277).'...' : $excerpt;
    }

    private function subjectLabel(?string $entity, ?string $location, bool $roman): string
    {
        $entity = $entity !== null ? trim($entity) : '';
        $location = $location !== null ? trim($location) : '';

        if ($entity !== '' && $location !== '') {
            return $roman ? $entity.' / '.$location : $entity.' in '.$location;
        }

        return $entity !== '' ? $entity : $location;
    }

    private function intentLabel(string $intent, bool $roman): string
    {
        $english = [
            'fee' => 'Fees',
            'eligibility' => 'Eligibility',
            'duration' => 'Duration',
            'admission' => 'Admission',
            'documents' => 'Documents',
            'overview' => 'Overview',
            'location' => 'Location',
            'centre' => 'Centre',
            'address' => 'Address',
            'delivery_mode' => 'Delivery mode',
            'online' => 'Online delivery',
            'exam' => 'Exam',
            'certification' => 'Certification',
            'intake' => 'Intake',
        ];

        $hindi = [
            'fee' => 'Fee',
            'eligibility' => 'Eligibility',
            'duration' => 'Duration',
            'admission' => 'Admission',
            'documents' => 'Documents',
            'overview' => 'Overview',
            'location' => 'Location',
            'centre' => 'Centre',
            'address' => 'Address',
            'delivery_mode' => 'Delivery mode',
            'online' => 'Online delivery',
            'exam' => 'Exam',
            'certification' => 'Certification',
            'intake' => 'Intake',
        ];

        $map = $roman ? $hindi : $english;

        return $map[$intent] ?? ucfirst(str_replace('_', ' ', $intent));
    }
}
