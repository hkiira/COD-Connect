<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class AfraStatusMapping extends Model
{
    public const FAILURE_CATEGORIES = [
        'unreachable',
        'no_answer',
        'refused',
        'wrong_address',
        'out_of_zone',
        'postponed',
        'damaged',
        'lost',
    ];

    protected $fillable = [
        'account_id',
        'afra_status_id',
        'comment_id',
        'is_return',
        'failure_category',
        'attempt_count',
        'order_status_id',
    ];

    protected $casts = [
        'is_return' => 'boolean',
        'attempt_count' => 'integer',
    ];

    public function comment()
    {
        return $this->belongsTo(Comment::class);
    }

    /**
     * Parses attempt numbers from French/English carrier status labels, e.g.
     * "2 fois", "3eme tentative", "tentative 2", "2e essai", "1st attempt".
     */
    public static function parseAttemptCount(?string $label): ?int
    {
        if ($label === null || trim($label) === '') {
            return null;
        }

        $normalized = strtolower(trim(Str::ascii($label)));

        $patterns = [
            '/\b(\d{1,2})\s*(?:eme|ere|er|e|st|nd|rd|th)?\s*(?:tentative|essai|appel|passage|fois|attempt|try|call)s?\b/',
            '/\b(?:tentative|essai|appel|passage|attempt|try|call)\s*(?:#|n°|no\.?|num\.?)?\s*(\d{1,2})\b/',
        ];

        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $normalized, $matches)) {
                $count = (int) $matches[1];
                if ($count >= 1 && $count <= 20) {
                    return $count;
                }
            }
        }

        return null;
    }

    /**
     * Infers a normalized failure category from French/English carrier status labels.
     */
    public static function inferFailureCategory(?string $label): ?string
    {
        if ($label === null || trim($label) === '') {
            return null;
        }

        $normalized = strtolower(trim(Str::ascii($label)));

        $rules = [
            'wrong_address' => [
                'adresse', 'address', 'erron', 'fausse adresse', 'wrong address', 'introuvable', 'incomplet',
            ],
            'out_of_zone' => [
                'hors zone', 'out of zone', 'zone non couverte', 'zone eloign', 'non desservi', 'remote area', 'coverage',
            ],
            'damaged' => [
                'endommage', 'casse', 'abime', 'damaged', 'broken', 'deterior', 'colis ouvert',
            ],
            'lost' => [
                'perdu', 'egare', 'lost', 'missing parcel', 'disparu', 'vol', 'stolen',
            ],
            'refused' => [
                'refus', 'refused', 'rejete', 'rejected', 'annule par client', 'ne veut plus', 'declined',
            ],
            'unreachable' => [
                'injoignable', 'unreachable', 'eteint', 'hors service', 'ferme', 'phone off', 'powered off', 'messagerie', 'boite vocale', 'voicemail', 'faux numero', 'wrong number', 'numero incorrect',
            ],
            'no_answer' => [
                'pas de reponse', 'sans reponse', 'ne repond', 'no answer', 'unanswered', 'aucune reponse', 'na pas repondu', 'absent',
            ],
            'postponed' => [
                'report', 'postpon', 'reprogramm', 'reschedul', 'rappel', 'plus tard', 'demain', 'rdv', 'rendez vous', 'rendez-vous',
            ],
        ];

        foreach ($rules as $category => $keywords) {
            foreach ($keywords as $keyword) {
                if (str_contains($normalized, $keyword)) {
                    return $category;
                }
            }
        }

        return null;
    }
}
