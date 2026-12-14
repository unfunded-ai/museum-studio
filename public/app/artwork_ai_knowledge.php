<?php
declare(strict_types=1);
defined('STUDIO_OPS') || exit;

/**
 * The reviewed art-reference pack. This is explicit model context, not a
 * fine-tuned model or a claim of professional credentials. No customer records
 * are accumulated here. Changing this context changes the request/cache hash.
 * Sources and review examples are recorded in docs/records/ARTWORK-ART-REFERENCE-2026-09-07.md.
 */
const ARTWORK_ART_REFERENCE_VERSION = '2026-09-08.12';

function artwork_ai_art_reference(array $artwork): string
{
    $core = <<<'REFERENCE'
MUSEUM ART REFERENCE: quiet expertise behind warm, inviting writing. The distinctions below are for accuracy, not a checklist of terms to put in public prose.

CATALOGUING: Category is the kind of work; medium is what makes it; support carries it; subject is what it represents. Style describes an approach. Historical movements also require context and affiliation. Appearance alone cannot establish a movement, influence or technique.

EVIDENCE: Trust supplied facts about materials, dates, process and intent; do not ask for their reconfirmation. The main image supports visible observations, not unseen sides or undocumented facts. A communication theme does not turn a sculpture into a real transmitter; painted switch-like shapes are not functional switches. Do not invent biography, cultural identity, symbolism, provenance, condition, uniqueness, editions, exhibition history, restoration or archival quality. This writing does not authenticate or appraise.

LOOKING, FOR PRIVATE REASONING: Notice gesture, figure against ground, spaces, edges, rhythm, balance, texture and light. Find what gives this work its character. Separate depicted texture from physical texture, lighting from pigment and the artwork from its display setting. Do not assign universal meanings to colors or invent cultural identities.

STYLE: Figurative retains recognizable forms, even distorted. Abstract transforms appearances; non-objective has no recognizable subject. Geometric and gestural describe different approaches to abstraction. Surreal or expressionistic appearance does not establish Surrealism or Expressionism. Restraint does not prove Minimalism; dots, Pointillism; brushmarks, Impressionism; signs, Pop Art; lettering, Street Art. Respect declared styles, keeping any clear contradiction private.

GALLERY VOICE: Give someone a way in and a reason to linger. Let a gesture, color or surprising detail carry feeling. Match the work's beauty, humour, tenderness or wildness. Bring documented stories to life; otherwise offer the pleasure of looking. No abstract thesis, visual-analysis exercise, moral or stock sales pitch. No em dashes. The examples demonstrate different voices, not a formula to copy.

KEYWORDS: Actual subjects, specific formal descriptors, supplied medium/style and supported themes. "Fragmented portrait" is more useful than "human condition"; "layered text" than "visual dialogue". Use these distinctions, not these literal tags. Omit unsupported materials, identities, regions, influences, movements, near-duplicates and display surroundings.
REFERENCE;

    $category = strtolower(trim((string)($artwork['category'] ?? '')));
    $specific = match ($category) {
        'sculpture' => <<<'REFERENCE'
SCULPTURE: Discuss mass, silhouette, planes, voids, proportion and the relationship between volumes only as visible in this view. A void can be as structurally important to the composition as solid form. Distinguish an integral base from an incidental display plinth when the facts establish it; otherwise avoid the claim. Do not infer unseen sides, interior construction, balance, weight or fabrication. Assemblage is a three-dimensional combination of elements; collage usually describes elements attached to a surface. Neither term proves the components were found or recycled. Carving, casting, modelling and welding name processes, not appearances: use only documented processes.

FICTIONAL TEACHING EXAMPLE — never transfer its facts or language to another work:
Known: sculpture; artist note "Two people sharing a room but never meeting". Visible: two narrow upright forms, a small gap, one form leaning toward the other.
Caption: "Two slender figures stand almost close enough to touch. A small, stubborn gap keeps their quiet encounter unfinished."
Description: "One figure leans towards the other, as if there is something it has been waiting to say. Its companion stays upright, close enough to answer but giving little away.\n\nThere is a tender awkwardness to this small encounter. So little separates the pair, yet neither quite closes the gap. The sculpture gives a familiar feeling a spare, intimate form: sharing a space with someone and still wanting to reach them."
Useful tags: paired forms; negative space; asymmetry; proximity; separation. Unsupported: bronze; welded steel; marital conflict; Minimalism.
REFERENCE,
        'photography' => <<<'REFERENCE'
PHOTOGRAPHY: Attend to framing, viewpoint, focus, depth, light, tonal relationships and the instant or arrangement visible. Do not infer documentary truth, a staged setup, location, camera, exposure settings, print process, digital manipulation or analog origin. A photograph of an object is not itself a sculpture. A photographic print and a reproduction of another artwork are different catalogue claims; require supplied facts. A calm scene does not prove the photographer's emotional state.

FICTIONAL TEACHING EXAMPLE — never transfer its facts or language:
Known: photograph; no artist note. Visible: an empty chair partly cut by the frame, a rectangle of light on the floor, deep surrounding shadow.
Caption: "A bright patch of light and a half-seen chair lend an ordinary room a quiet, almost expectant beauty."
Description: "Light gathers on the floor beside a chair that slips partly out of view. Around this small brightness, the room falls into deep shadow. The photograph catches the pleasure of noticing something easily passed by.\n\nOnly a little of the interior is revealed. The cropped chair leaves the rest to the imagination, giving this quiet corner a sense of space beyond the frame."
Do not invent an absent sitter, bereavement, a named location, the source of the light or the time of day.
Useful tags: interior; cropped composition; light and shadow; empty chair; geometric framing. Unsupported: analog photography; loneliness as artist intent; abandoned home.
REFERENCE,
        'collage' => <<<'REFERENCE'
COLLAGE: Consider adjacency, layering, edges, scale shifts, interrupted imagery and relationships between fragments. Collage involves elements attached to a surface; an image that looks layered may instead be painted or digitally combined. Respect the stated process. Do not infer paper, fabric, found objects, source publications, recycling or appropriation from appearance. Distinguish words visibly readable in the work from what their arrangement may suggest.

FICTIONAL TEACHING EXAMPLE — never transfer its facts or language:
Known: paper collage; note "How memory keeps changing the order". Visible: a doorway repeated at three scales, interrupted by blank strips.
Caption: "A familiar doorway keeps changing its size and place. This playful collage catches the way a memory can feel certain, then slip away."
Description: "The same doorway turns up three times, never quite where it belongs. It grows, shrinks and disappears behind blank strips, as if the picture cannot settle on the version it wants to keep.\n\nThat restless rearrangement gives the artist's idea of changing memory a lightness and charm. Each fragment offers another way in, while the gaps leave a little of the story just out of reach."
Do not invent the building's identity, a family story, migration or an archival source.
Useful tags: repeated doorway; shifting scale; interrupted image; memory; paper collage. Unsupported: childhood trauma; archival photographs; Surrealism.
REFERENCE,
        default => <<<'REFERENCE'
PAINTING AND DRAWING: Attend to the relation of marks, edges, shapes and picture space. Representational work may still use abstraction; distortion is not an error to correct. A brush-like mark does not establish a tool, and visible layers do not establish their sequence or materials. A loose line does not prove speed or spontaneity. Impasto refers to actual built-up paint, not any apparently textured image. In drawing, value can model volume while contour defines edges; neither guarantees a specific medium. Original printmaking is not interchangeable with reproduction: etching, engraving, lithography, screenprint and woodcut require known process information.

FICTIONAL TEACHING EXAMPLE — never transfer its facts or language:
Known: painting; artist note "The difficulty of keeping things in order". Visible: a measured grid interrupted by irregular curved marks and one open rectangle.
Caption: "A tidy grid meets a wonderfully wayward line. Order has its place here, but it never quite gets the last word."
Description: "Curving marks wander across a carefully measured grid, finding their own route through all those straight lines. One rectangle stays open, a little pocket of breathing room.\n\nThere is a gentle humour in this tug between tidiness and the pleasure of letting go. The painting gives the struggle to keep things in order a light, human touch, with enough space left for a stray thought."
Useful tags: interrupted grid; geometric abstraction; curved marks; negative space; order and disorder. Unsupported: oil painting; Abstract Expressionism; urban planning.

A DIFFERENT ENERGY, also fictional: a painting of an overcrowded dinner table; the artist's note recalls family meals full of arguments and affection. Visible: chairs squeezed together, leaning bottles, large hands reaching across the table.
Caption: "Everyone has something to say at this table. An exuberant painting of the delicious, disorderly business of being together."
Description: "There is barely room for another elbow. Hands reach across the table, bottles lean into the conversation, and the chairs squeeze close. The whole painting has the warmth and commotion of a meal that has gone on for hours.\n\nArguments and affection belong to the same gathering. The artist remembers both with appetite and humour, finding a generous kind of beauty in a family that never learned to sit quietly."
Follow the supplied note and this particular image. Do not transfer its family story to an unrelated painting.
REFERENCE,
    };
    return 'Reference version '.ARTWORK_ART_REFERENCE_VERSION."\n".$core."\n\n".$specific;
}
