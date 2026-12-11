"""Taxonomy v1 definition (SPEC 6.3 + 6.7) for the Taste Lab W3 bake-off."""

from __future__ import annotations

from typing import Any

CHOICE_ATTRIBUTES: list[dict[str, Any]] = [
    {
        "key": "visual_style",
        "label": "Visual Style",
        "group": "Style",
        "core": True,
        "instructions": "Which visual design style best characterizes this website's above-the-fold aesthetic?",
        "criteria": {
            "minimal": "Stripped-back, quiet, restrained composition with ample negative space and minimal decoration.",
            "editorial": "Magazine or publication feel with strong typographic hierarchy, reading columns, and curatorial pacing.",
            "swiss/grid": "Strict mathematical grid alignment, visible structural order, crisp sans-serif type, and disciplined proportions.",
            "brutalist": "Raw, anti-polish aesthetic with exposed structure, stark contrast, unstyled or system-like type, or jarring layout.",
            "corporate-clean": "Polished, trustworthy commercial or SaaS aesthetic with clear hierarchy, balanced sections, and standard UI clarity.",
            "luxury": "High-end prestige feel using refined restraint, sculptural photography, generous spacing, and muted or rich tones.",
            "playful": "Lighthearted, approachable, energetic design with bright accents, whimsical shapes, or cheerful character.",
            "techno/futuristic": "High-tech dark or glowing UI, sci-fi lighting, shaders, gradients, or precision developer-tool aesthetic.",
            "organic/natural": "Earthy, tactile, grounded aesthetic with warm natural tones, botanical/outdoor imagery, or handcrafted textures.",
            "retro/vintage": "Nostalgic visual language referencing past decades (70s/80s/90s print, early OS windows, or classic signage).",
            "maximalist": "Dense, exuberant, layered composition packed with color, collage, stickers, or visual stimuli.",
            "illustrative": "Custom vector, hand-drawn, or character illustration serves as the primary visual anchor.",
        },
    },
    {
        "key": "layout",
        "label": "Layout Structure",
        "group": "Layout",
        "core": True,
        "instructions": "What is the primary layout structure of the above-the-fold screen?",
        "criteria": {
            "classic grid": "Standard aligned columns and rows with predictable margins and balanced alignment.",
            "asymmetric/broken grid": "Intentional off-axis placement, overlapping columns, or varied irregular proportions.",
            "single-column narrative": "Centered or linear vertical flow focused on reading or sequential storytelling.",
            "split screen": "Screen divided into two prominent side-by-side panes (e.g., text on one side, media on the other).",
            "bento/cards": "Modular boxed tiles or rounded cards arranged in a multi-cell mosaic or dashboard grid.",
            "full-bleed media": "Edge-to-edge hero photography, video, or canvas filling the viewport behind overlaid type.",
        },
    },
    {
        "key": "color_mode",
        "label": "Color Mode",
        "group": "Colour",
        "core": True,
        "instructions": "What is the dominant background color mode of the above-the-fold screen?",
        "criteria": {
            "light": "Predominantly light/white/cream/pastel background with dark text.",
            "dark": "Predominantly dark/black/charcoal/deep-navy background with light text.",
            "mixed": "Significant split between large dark and light regions, or saturated mid-tone backgrounds.",
        },
    },
    {
        "key": "type_primary",
        "label": "Primary Typography",
        "group": "Type",
        "core": True,
        "instructions": "Which typeface category dominates the headlines and primary display copy?",
        "criteria": {
            "serif": "Classic, editorial, or high-contrast serif letterforms.",
            "sans": "Clean grotesque, geometric, or humanist sans-serif letterforms.",
            "mono": "Fixed-width monospace or typewriter-inspired letterforms.",
            "display/decorative": "Expressive, custom, condensed, pixel, bubble, or novelty display lettering.",
            "mixed": "Two contrasting primary headline styles used with near-equal prominence (e.g., serif + sans).",
        },
    },
    {
        "key": "imagery",
        "label": "Imagery Type",
        "group": "Imagery",
        "core": True,
        "instructions": "What kind of visual media dominates the above-the-fold composition?",
        "criteria": {
            "photography": "Real-world editorial, lifestyle, architectural, or portrait photography.",
            "illustration": "2D vector art, hand-drawn illustrations, cartoons, or flat graphics.",
            "3D/render": "Rendered 3D objects, WebGL scenes, or photorealistic CGI.",
            "type-only": "Pure typography and color blocks with little or no pictorial media.",
            "product shots": "Clean UI mockups, hardware renders, or studio isolated product cutouts.",
            "video/motion-led": "Dynamic full-bleed motion/film frames or interactive generative canvas.",
        },
    },
    {
        "key": "industry",
        "label": "Industry",
        "group": "Context",
        "core": False,
        "in_preference_model": False,
        "instructions": "Which industry or domain does this website belong to?",
        "criteria": {
            "saas_devtools": "Software-as-a-service, developer tools, AI, or cloud platforms.",
            "agency_studio": "Design agency, creative studio, branding, or digital consultancy.",
            "portfolio_personal": "Individual designer, photographer, artist, or developer portfolio.",
            "ecommerce_retail": "Online retail, consumer goods, books, or specialty shops.",
            "fashion_luxury": "Luxury goods, luggage, apparel, watches, or high-end audio/design.",
            "media_editorial": "Magazine, publication, blog, news, or cultural journal.",
            "architecture_interiors": "Architecture, urban design, furniture, or interior spaces.",
            "food_beverage": "Restaurants, wine, coffee, snacks, or hospitality.",
            "health_wellness": "Mental health, meditation, fitness, skincare, or healthcare.",
            "fintech_finance": "Payments, banking, financial infrastructure, or crypto.",
            "education": "Learning platforms, courses, or research institutions.",
            "arts_culture": "Museums, galleries, cultural archives, or art projects.",
            "music_entertainment": "Music labels, radio, streaming, games, or entertainment.",
            "hardware_industrial": "Consumer electronics, automotive, audio hardware, or industrial.",
            "other": "Any industry not fitting the categories above.",
        },
    },
]

SCORE_ATTRIBUTES: list[dict[str, Any]] = [
    {
        "key": "density",
        "label": "Information Density",
        "group": "Layout",
        "core": True,
        "instructions": "How dense vs airy is the information and element packing above the fold (1 = very airy, 5 = very dense)?",
        "criteria": [
            "1 - Very airy: minimal elements, single focal point, almost empty canvas.",
            "2 - Airy: spacious layout with few elements and clear breathing room.",
            "3 - Balanced: typical hero section with headline, subcopy, CTA, and visual.",
            "4 - Dense: many navigation items, widgets, cards, or text blocks packed together.",
            "5 - Very dense: maximalist wall of content, data, tiles, or overlapping elements.",
        ],
    },
    {
        "key": "whitespace",
        "label": "Whitespace",
        "group": "Layout",
        "core": False,
        "instructions": "How generous is the negative space / breathing room around elements (1 = tight, 5 = very generous)?",
        "criteria": [
            "1 - Tight: edge-to-edge packed elements with almost no empty margins.",
            "2 - Compact: narrow gutters and small padding between sections.",
            "3 - Moderate: standard comfortable web spacing.",
            "4 - Generous: wide margins and ample open space around content.",
            "5 - Very generous: expansive empty canvas dominating the viewport.",
        ],
    },
    {
        "key": "color_temperature",
        "label": "Color Temperature",
        "group": "Colour",
        "core": True,
        "instructions": "How cool vs warm is the overall color palette (1 = very cool, 5 = very warm)?",
        "criteria": [
            "1 - Very cool: icy blues, cyans, cool slate grays, or stark clinical tones.",
            "2 - Cool: neutral-cool whites, blue-grays, or cool purples.",
            "3 - Neutral: balanced achromatic black/white/gray or mixed cool and warm.",
            "4 - Warm: creams, off-whites, earth tones, amber, or terracotta accents.",
            "5 - Very warm: rich reds, oranges, yellows, warm browns, or golden hues.",
        ],
    },
    {
        "key": "saturation",
        "label": "Color Saturation",
        "group": "Colour",
        "core": False,
        "instructions": "How muted vs vivid are the colors used on the page (1 = muted/achromatic, 5 = vivid/neon)?",
        "criteria": [
            "1 - Muted/achromatic: pure monochrome, grayscale, or very desaturated neutrals.",
            "2 - Subdued: soft pastels, dusty earth tones, or low-chroma accents.",
            "3 - Moderate: balanced natural photography or standard brand accents.",
            "4 - Vibrant: rich, saturated primary or brand colors.",
            "5 - Vivid/neon: intense, electric, high-chroma color saturation throughout.",
        ],
    },
    {
        "key": "contrast",
        "label": "Visual Contrast",
        "group": "Colour",
        "core": False,
        "instructions": "How soft vs stark is the tonal contrast between background and foreground (1 = soft, 5 = stark)?",
        "criteria": [
            "1 - Soft: low-contrast tone-on-tone surfaces and gentle grays.",
            "2 - Gentle: smooth transitions and moderate tonal separation.",
            "3 - Standard: normal readable contrast.",
            "4 - High: crisp separation between bright surfaces and dark ink or vice versa.",
            "5 - Stark: extreme #000/#FFF or razor-sharp high-contrast edges.",
        ],
    },
    {
        "key": "type_scale",
        "label": "Typography Scale",
        "group": "Type",
        "core": True,
        "instructions": "How restrained vs dramatic is the headline-to-body size ratio (1 = restrained, 5 = dramatic oversized headlines)?",
        "criteria": [
            "1 - Restrained: uniform small text sizes with minimal hierarchy jump.",
            "2 - Modest: subtly larger headings suitable for reading-heavy pages.",
            "3 - Standard: clear conventional hero headline over body copy.",
            "4 - Bold: large expressive display headline commanding attention.",
            "5 - Dramatic: massive edge-to-edge or poster-scale typography.",
        ],
    },
    {
        "key": "corners",
        "label": "Corner Roundness",
        "group": "Shape",
        "core": False,
        "instructions": "How sharp vs rounded are containers, cards, buttons, and image frames (1 = sharp 0px, 5 = very rounded/pill)?",
        "criteria": [
            "1 - Sharp: strictly 0px square corners everywhere.",
            "2 - Slightly softened: subtle 2-4px radii on buttons or inputs.",
            "3 - Moderate: classic 6-12px rounded cards and buttons.",
            "4 - Rounded: prominent 16-24px soft containers and media frames.",
            "5 - Very rounded: pill shapes, blobs, circles, and heavily curved cards.",
        ],
    },
]

ORNAMENT_TAGS: list[dict[str, str]] = [
    {"key": "ornament_gradients", "label": "Gradients", "desc": "Visible color gradients in backgrounds, cards, buttons, or glows."},
    {"key": "ornament_drop_shadows", "label": "Drop Shadows", "desc": "Noticeable layered shadows lifting cards, mockups, or buttons."},
    {"key": "ornament_grain_noise", "label": "Grain / Noise", "desc": "Visible film grain, stipple, or paper noise texture overlay."},
    {"key": "ornament_visible_borders", "label": "Visible Borders / Rules", "desc": "Explicit 1px grid lines, hairlines, dividers, or framed boxes."},
    {"key": "ornament_icons_in_circles", "label": "Icons in Circles", "desc": "Small icons enclosed inside circular or squircle badges."},
    {"key": "ornament_pill_buttons", "label": "Pill Buttons", "desc": "Fully rounded capsule/pill-shaped CTA buttons or badges."},
    {"key": "ornament_equal_card_grids", "label": "Equal Card Grids", "desc": "Uniform repeating row/column grids of similarly sized cards."},
    {"key": "ornament_stat_boxes", "label": "Stat Boxes", "desc": "Highlighted metric/KPI callout boxes showing big numbers."},
    {"key": "ornament_overlapping_elements", "label": "Overlapping Elements", "desc": "Text, badges, or images intentionally layered or overlapping edges."},
    {"key": "ornament_oversized_numbers", "label": "Oversized Numbers", "desc": "Large decorative index numbers (01, 02) or typographic numerals."},
]

MOOD_TAGS: list[dict[str, str]] = [
    {"key": "mood_calm", "label": "Calm", "desc": "Peaceful, unhurried, quiet, and spacious atmosphere."},
    {"key": "mood_bold", "label": "Bold", "desc": "Confident, assertive, high-impact visual presence."},
    {"key": "mood_playful", "label": "Playful", "desc": "Fun, whimsical, friendly, or lighthearted energy."},
    {"key": "mood_serious", "label": "Serious", "desc": "Authoritative, sober, formal, or earnest tone."},
    {"key": "mood_warm", "label": "Warm", "desc": "Inviting, human, cozy, or tactile emotional feel."},
    {"key": "mood_premium", "label": "Premium", "desc": "Refined, expensive, curated, and aspirational craft."},
    {"key": "mood_raw", "label": "Raw", "desc": "Unpolished, gritty, brutalist, or deliberately rough around the edges."},
    {"key": "mood_technical", "label": "Technical", "desc": "Engineered, precise, systematic, or spec-sheet oriented."},
    {"key": "mood_friendly", "label": "Friendly", "desc": "Approachable, accessible, welcoming, and clear."},
    {"key": "mood_experimental", "label": "Experimental", "desc": "Avant-garde, unconventional, boundary-pushing layout or navigation."},
]

QUALITY_QUESTIONS: list[dict[str, Any]] = [
    {
        "key": "is_finished_site",
        "instructions": "Is this a finished, professionally designed website (NOT a parked domain, blank/error page, Cloudflare challenge, login wall, or under-construction placeholder)?",
        "criteria": {
            "true": "A complete, working, intentionally designed website.",
            "false": "An error page, bot/captcha wall, parked domain, empty screen, or broken page.",
        },
    },
    {
        "key": "obstructed",
        "instructions": "Does a cookie banner, modal popup, newsletter gate, or overlay cover a significant part of the above-the-fold screen?",
        "criteria": {
            "true": "A modal, cookie banner, or overlay blocks a major portion of the hero/content.",
            "false": "Clean view with no major modal or only a tiny unobtrusive footer notice.",
        },
    },
    {
        "key": "is_high_quality",
        "instructions": "Would a professional web designer consider this site's visual craft and execution high quality?",
        "criteria": {
            "true": "Strong typography, intentional layout, cohesive visual craft.",
            "false": "Generic, dated, poorly aligned, broken, or low-craft execution.",
        },
    },
]

TAG_ATTRIBUTES: list[dict[str, Any]] = [
    {
        "key": t["key"],
        "label": t["label"],
        "group": "Detail",
        "instructions": f"Does the website visibly exhibit '{t['label']}'? ({t['desc']})",
        "criteria": {
            "true": f"Clearly present above the fold: {t['desc']}",
            "false": f"Absent or negligible above the fold.",
        },
    }
    for t in ORNAMENT_TAGS
] + [
    {
        "key": t["key"],
        "label": t["label"],
        "group": "Mood",
        "instructions": f"Does the website convey a '{t['label']}' mood? ({t['desc']})",
        "criteria": {
            "true": f"Yes, the design strongly conveys this mood: {t['desc']}",
            "false": "No, this mood is not a notable characteristic.",
        },
    }
    for t in MOOD_TAGS
]


def build_decisions_questions(include_quality: bool = True) -> dict[str, Any]:
    """Build the OpenRouter Decisions API `questions` map."""
    q: dict[str, Any] = {}
    for attr in CHOICE_ATTRIBUTES:
        q[attr["key"]] = {
            "type": "choice",
            "instructions": attr["instructions"],
            "criteria": attr["criteria"],
        }
    for attr in SCORE_ATTRIBUTES:
        q[attr["key"]] = {
            "type": "score",
            "instructions": attr["instructions"],
            "criteria": attr["criteria"],
        }
    for attr in TAG_ATTRIBUTES:
        q[attr["key"]] = {
            "type": "noul",
            "instructions": attr["instructions"],
            "criteria": attr["criteria"],
        }
    if include_quality:
        for attr in QUALITY_QUESTIONS:
            q[attr["key"]] = {
                "type": "noul",
                "instructions": attr["instructions"],
                "criteria": attr["criteria"],
            }
    return q


def all_keys(include_quality: bool = True) -> list[str]:
    keys = (
        [a["key"] for a in CHOICE_ATTRIBUTES]
        + [a["key"] for a in SCORE_ATTRIBUTES]
        + [a["key"] for a in TAG_ATTRIBUTES]
    )
    if include_quality:
        keys += [a["key"] for a in QUALITY_QUESTIONS]
    return keys
