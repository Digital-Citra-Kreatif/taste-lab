<?php

declare(strict_types=1);

use App\Services\Taste\Profile\ProfileGroundingChecker;
use Illuminate\Support\Facades\Log;
use TasteLab\PreferenceEngine\Export\NeutralAttribute;
use TasteLab\PreferenceEngine\Export\ProfileData;
use TasteLab\PreferenceEngine\Export\ProfileTrait;
use TasteLab\PreferenceEngine\Export\UnclearAttribute;
use TasteLab\PreferenceEngine\Feature\AttributeDefinition;
use TasteLab\PreferenceEngine\Feature\FeatureSpace;
use TasteLab\PreferenceEngine\Model\Posterior;

function makeSampleProfileData(): ProfileData
{
    $space = new FeatureSpace([
        AttributeDefinition::choice('type_primary', 'Type', ['serif', 'sans'], core: true),
        AttributeDefinition::choice('visual_style', 'Style', ['editorial', 'brutalist'], core: true),
        AttributeDefinition::score('density', 'Layout', core: true),
        AttributeDefinition::score('corners', 'Shape', core: false),
        AttributeDefinition::tag('ornament_stat_boxes', 'Detail', core: false),
    ]);
    $posterior = Posterior::initial($space);

    return new ProfileData(
        likes: [
            new ProfileTrait('type_primary', 'serif', 0.85, 0.94, 1.7, 0.08, true),
            new ProfileTrait('visual_style', 'editorial', 0.78, 0.91, 1.56, 0.09, true),
            new ProfileTrait('density', 'low', 0.65, 0.88, -1.3, 0.12, true),
        ],
        dislikes: [
            new ProfileTrait('visual_style', 'brutalist', 0.72, 0.89, -1.44, 0.10, true),
            new ProfileTrait('ornament_stat_boxes', 'yes', 0.70, 0.87, 1.4, 0.11, true),
        ],
        neutral: [
            new NeutralAttribute('corners', 0.86),
        ],
        unclear: [
            new UnclearAttribute('density', 0.55),
        ],
        effectivePosterior: $posterior,
    );
}

it('copies confidence from the exporter and keeps valid grounded items', function (): void {
    $exporter = makeSampleProfileData();
    $checker = new ProfileGroundingChecker;

    $rawOutput = [
        'summary' => 'Editorial serif preference.',
        'directions' => [['name' => 'Warm editorial', 'share' => 1.0]],
        'likes' => [
            [
                'attribute' => 'type_primary',
                'value' => 'serif',
                'strength' => 0.85,
                'confidence' => 0.12, // untrusted model confidence -> must become 0.94
                'why' => 'Consistently liked editorial serif headlines.',
                'evidence' => ['design-like-1'],
            ],
        ],
        'dislikes' => [
            [
                'attribute' => 'visual_style',
                'value' => 'brutalist',
                'strength' => 0.72,
                'confidence' => 0.99, // untrusted -> must become 0.89
                'why' => 'Rejected harsh brutalist layouts.',
                'evidence' => ['design-dislike-1'],
            ],
        ],
        'neutral' => [['attribute' => 'corners', 'note' => 'Mixed corners.']],
        'unclear' => [['attribute' => 'density', 'note' => 'Needs more swipes.']],
        'tensions' => [],
        'tokens_direction' => ['type' => 'Serif', 'palette' => 'Warm', 'spacing' => 'Airy', 'radius' => 'Sharp', 'imagery' => 'Photo'],
        'do' => ['Use serif headlines'],
        'dont' => ['Avoid brutalist clutter'],
        'narrative_md' => 'Narrative text.',
    ];

    $result = $checker->evaluate($rawOutput, $exporter, [
        'design-like-1' => 'like',
        'design-dislike-1' => 'dislike',
    ]);

    expect($result->exceedsThreshold())->toBeFalse()
        ->and($result->dropRatio)->toBe(0.0)
        ->and($result->cleanedOutput['likes'][0]['confidence'])->toBe(0.94)
        ->and($result->cleanedOutput['dislikes'][0]['confidence'])->toBe(0.89);
});

it('drops and logs items failing unknown attribute, direction mismatch, choice value mismatch, or wrong-verdict evidence', function (): void {
    Log::spy();

    $exporter = makeSampleProfileData();
    $checker = new ProfileGroundingChecker;

    $rawOutput = [
        'likes' => [
            [
                'attribute' => 'type_primary',
                'value' => 'serif',
                'strength' => 0.85,
                'confidence' => 0.5,
                'why' => 'Valid item.',
                'evidence' => ['d-like-1'],
            ],
            [
                'attribute' => 'invented_attribute',
                'value' => 'fancy',
                'strength' => 0.8,
                'confidence' => 0.9,
                'why' => 'Hallucinated attribute.',
                'evidence' => ['d-like-1'],
            ],
            [
                'attribute' => 'visual_style',
                'value' => 'brutalist', // exists in dislikes, NOT likes -> direction mismatch
                'strength' => 0.7,
                'confidence' => 0.8,
                'why' => 'Direction mismatch.',
                'evidence' => ['d-like-1'],
            ],
            [
                'attribute' => 'visual_style',
                'value' => 'editorial',
                'strength' => 0.78,
                'confidence' => 0.9,
                'why' => 'Wrong-verdict evidence.',
                'evidence' => ['d-dislike-1'], // disliked design cited for like!
            ],
            [
                'attribute' => 'density',
                'value' => 'low',
                'strength' => 0.65,
                'confidence' => 0.8,
                'why' => 'Non-session design ID.',
                'evidence' => ['d-outside-session'],
            ],
        ],
        'dislikes' => [
            [
                'attribute' => 'type_primary',
                'value' => 'serif', // only in likes -> direction mismatch
                'strength' => 0.5,
                'confidence' => 0.5,
                'why' => 'Opposite direction.',
                'evidence' => ['d-dislike-1'],
            ],
        ],
        'neutral' => [
            ['attribute' => 'corners', 'note' => 'Ok'],
            ['attribute' => 'fake_neutral', 'note' => 'Drop me'],
        ],
        'unclear' => [],
    ];

    $result = $checker->applyAndLog($rawOutput, $exporter, [
        'd-like-1' => 'like',
        'd-dislike-1' => 'dislike',
    ], 'session-1');

    // Only 1 of 6 polar items survived; 5 dropped => 83.3% > 20%.
    expect($result->checkedPolarCount)->toBe(6)
        ->and($result->droppedPolarCount)->toBe(5)
        ->and($result->exceedsThreshold())->toBeTrue()
        ->and($result->cleanedOutput['likes'])->toHaveCount(1)
        ->and($result->cleanedOutput['likes'][0]['attribute'])->toBe('type_primary')
        ->and($result->cleanedOutput['dislikes'])->toBe([])
        ->and($result->cleanedOutput['neutral'])->toHaveCount(1);

    Log::shouldHaveReceived('warning')->times(6);
});

it('accepts up to 20 percent dropped items without exceeding threshold and flags above 20 percent', function (): void {
    $exporter = makeSampleProfileData();
    $checker = new ProfileGroundingChecker;

    $makeValidLike = fn (string $attr, string $val) => [
        'attribute' => $attr,
        'value' => $val,
        'strength' => 0.8,
        'confidence' => 0.5,
        'why' => 'Valid',
        'evidence' => ['d-like'],
    ];

    // 1 of 5 dropped = 20.0% => does NOT exceed > 20% threshold.
    $atBoundary = [
        'likes' => [
            $makeValidLike('type_primary', 'serif'),
            $makeValidLike('visual_style', 'editorial'),
            $makeValidLike('density', 'low'),
            [
                'attribute' => 'hallucinated',
                'value' => 'nope',
                'strength' => 0.5,
                'confidence' => 0.5,
                'why' => 'Bad',
                'evidence' => ['d-like'],
            ],
        ],
        'dislikes' => [
            [
                'attribute' => 'visual_style',
                'value' => 'brutalist',
                'strength' => 0.7,
                'confidence' => 0.5,
                'why' => 'Valid dislike',
                'evidence' => ['d-dislike'],
            ],
        ],
        'neutral' => [],
        'unclear' => [],
    ];

    $resBoundary = $checker->evaluate($atBoundary, $exporter, ['d-like' => 'like', 'd-dislike' => 'dislike']);
    expect($resBoundary->dropRatio)->toBe(0.2)
        ->and($resBoundary->exceedsThreshold())->toBeFalse();

    // 2 of 5 dropped = 40.0% => exceeds > 20% threshold.
    $overBoundary = $atBoundary;
    $overBoundary['dislikes'][0]['evidence'] = ['d-like']; // wrong verdict!

    $resOver = $checker->evaluate($overBoundary, $exporter, ['d-like' => 'like', 'd-dislike' => 'dislike']);
    expect($resOver->dropRatio)->toBe(0.4)
        ->and($resOver->exceedsThreshold())->toBeTrue();
});
