<?php
declare(strict_types=1);

/** Spherical polygon area in square metres. Points are [lat, lng]. */
function polygon_area_sqm(array $points): float
{
    $count = count($points);
    if ($count < 3) {
        return 0.0;
    }

    $sum = 0.0;
    for ($i = 0; $i < $count; $i++) {
        [$lat1, $lng1] = $points[$i];
        [$lat2, $lng2] = $points[($i + 1) % $count];
        $sum += deg2rad($lng2 - $lng1) * (2 + sin(deg2rad($lat1)) + sin(deg2rad($lat2)));
    }

    return abs($sum * 6378137 * 6378137 / 2);
}

/** Great-circle length of a polyline in metres. */
function polyline_length_m(array $points): float
{
    $count = count($points);
    if ($count < 2) {
        return 0.0;
    }

    $total = 0.0;
    for ($i = 1; $i < $count; $i++) {
        [$lat1, $lng1] = $points[$i - 1];
        [$lat2, $lng2] = $points[$i];
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);
        $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;
        $total += 6378137 * 2 * asin(min(1.0, sqrt($a)));
    }
    return $total;
}

/** True when a latitude and longitude point is inside a polygon. */
function point_in_polygon(float $lat, float $lng, array $points): bool
{
    $count = count($points);
    if ($count < 3) {
        return false;
    }

    $inside = false;
    for ($i = 0, $j = $count - 1; $i < $count; $j = $i++) {
        [$latI, $lngI] = $points[$i];
        [$latJ, $lngJ] = $points[$j];
        $crosses = ($lngI > $lng) !== ($lngJ > $lng);
        if ($crosses && $lat < (($latJ - $latI) * ($lng - $lngI)) / ($lngJ - $lngI) + $latI) {
            $inside = !$inside;
        }
    }
    return $inside;
}

function polygon_centroid(array $points): array
{
    $count = count($points);
    if ($count === 0) {
        return [0.0, 0.0];
    }
    $lat = 0.0;
    $lng = 0.0;
    foreach ($points as $point) {
        $lat += (float) $point[0];
        $lng += (float) $point[1];
    }
    return [$lat / $count, $lng / $count];
}

function escape_xml(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_XML1, 'UTF-8');
}

/** Fit a shape into an SVG box while keeping its proportions. */
function svg_normalizer(array $points, int $padding = 20): array
{
    $lats = array_map(static fn (array $p): float => (float) $p[0], $points);
    $lngs = array_map(static fn (array $p): float => (float) $p[1], $points);
    $maxLat = max($lats);
    $minLat = min($lats);
    $maxLng = max($lngs);
    $minLng = min($lngs);

    $lngScale = cos(deg2rad(($maxLat + $minLat) / 2));
    if (abs($lngScale) < 0.01) {
        $lngScale = 0.01;
    }

    $spanX = max(($maxLng - $minLng) * $lngScale, 1e-9);
    $spanY = max($maxLat - $minLat, 1e-9);
    $scale = (1024 - $padding * 2) / max($spanX, $spanY);

    $width = max(160, (int) round($spanX * $scale + $padding * 2));
    $height = max(160, (int) round($spanY * $scale + $padding * 2));

    return [
        'width' => $width,
        'height' => $height,
        'toXY' => static function (array $point) use ($minLng, $maxLat, $lngScale, $scale, $padding): array {
            return [
                ($point[1] - $minLng) * $lngScale * $scale + $padding,
                ($maxLat - $point[0]) * $scale + $padding,
            ];
        },
    ];
}

function fence_dash_pattern(string $fenceType): string
{
    return match (strtolower(trim($fenceType))) {
        'electric' => '2 5',
        'barbed wire' => '7 3',
        'mesh', 'wallaby mesh' => '1 4',
        'hedge' => '10 4',
        default => '0',
    };
}

/**
 * The place at a fraction of the way round an area, or along a fence line.
 * It returns the point and the direction of the edge, in metres.
 */
function perimeter_point_at(array $points, float $fraction, bool $ring = true): ?array
{
    $count = count($points);
    if ($count < ($ring ? 3 : 2)) {
        return null;
    }
    [$lat0, $lng0] = $points[0];
    $perLng = 111320 * max(cos(deg2rad($lat0)), 0.01);
    $perLat = 110574.0;

    $xy = [];
    foreach ($points as $point) {
        $xy[] = [((float) $point[1] - $lng0) * $perLng, ((float) $point[0] - $lat0) * $perLat];
    }

    $segments = [];
    $total = 0.0;
    $edges = $ring ? $count : $count - 1;
    for ($i = 0; $i < $edges; $i += 1) {
        $a = $xy[$i];
        $b = $xy[($i + 1) % $count];
        $length = hypot($b[0] - $a[0], $b[1] - $a[1]);
        $segments[] = ['a' => $a, 'b' => $b, 'length' => $length, 'start' => $total];
        $total += $length;
    }
    if ($total <= 0) {
        return null;
    }

    $distance = max(0.0, min(1.0, $fraction)) * $total;
    $segment = $segments[count($segments) - 1];
    if ($distance < $total) {
        foreach ($segments as $item) {
            if ($distance <= $item['start'] + $item['length']) {
                $segment = $item;
                break;
            }
        }
    }
    $t = $segment['length'] > 0
        ? max(0.0, min(1.0, ($distance - $segment['start']) / $segment['length']))
        : 0.0;
    $x = $segment['a'][0] + ($segment['b'][0] - $segment['a'][0]) * $t;
    $y = $segment['a'][1] + ($segment['b'][1] - $segment['a'][1]) * $t;
    $dir = $segment['length'] > 0
        ? [($segment['b'][0] - $segment['a'][0]) / $segment['length'], ($segment['b'][1] - $segment['a'][1]) / $segment['length']]
        : [1.0, 0.0];

    return [
        'point' => [$lat0 + $y / $perLat, $lng0 + $x / $perLng],
        'dir' => $dir,
    ];
}

/** The fraction of the way round an area, or along a line, nearest to this place. */
function perimeter_fraction_near(array $points, array $target, bool $ring = true): float
{
    $count = count($points);
    if ($count < ($ring ? 3 : 2)) {
        return 0.0;
    }
    [$lat0, $lng0] = $points[0];
    $perLng = 111320 * max(cos(deg2rad($lat0)), 0.01);
    $perLat = 110574.0;
    $here = [((float) $target[1] - $lng0) * $perLng, ((float) $target[0] - $lat0) * $perLat];

    $edges = $ring ? $count : $count - 1;
    $start = 0.0;
    $total = 0.0;
    $segments = [];
    for ($i = 0; $i < $edges; $i += 1) {
        $a = [((float) $points[$i][1] - $lng0) * $perLng, ((float) $points[$i][0] - $lat0) * $perLat];
        $next = $points[($i + 1) % $count];
        $b = [((float) $next[1] - $lng0) * $perLng, ((float) $next[0] - $lat0) * $perLat];
        $length = hypot($b[0] - $a[0], $b[1] - $a[1]);
        $segments[] = ['a' => $a, 'b' => $b, 'length' => $length, 'start' => $start];
        $start += $length;
    }
    $total = $start;
    if ($total <= 0) {
        return 0.0;
    }

    $best = ['distance' => INF, 'at' => 0.0];
    foreach ($segments as $segment) {
        $dx = $segment['b'][0] - $segment['a'][0];
        $dy = $segment['b'][1] - $segment['a'][1];
        $lengthSq = $dx * $dx + $dy * $dy;
        $t = $lengthSq > 0
            ? max(0.0, min(1.0, (($here[0] - $segment['a'][0]) * $dx + ($here[1] - $segment['a'][1]) * $dy) / $lengthSq))
            : 0.0;
        $distance = hypot(
            $here[0] - ($segment['a'][0] + $dx * $t),
            $here[1] - ($segment['a'][1] + $dy * $t),
        );
        if ($distance < $best['distance']) {
            $best = ['distance' => $distance, 'at' => ($segment['start'] + $segment['length'] * $t) / $total];
        }
    }
    return $best['at'];
}

/**
 * The gates of an area or fence line as SVG: the opening, the leaf and its arc.
 * Each gate is one group with data-role="gate".
 */
function gate_svg(array $points, array $gates, callable $toXY, bool $isLine, string $color): string
{
    $out = '';
    $perLat = 110574.0;
    foreach ($gates as $gate) {
        if (!is_array($gate)) {
            continue;
        }
        $place = perimeter_point_at($points, (float) ($gate['at'] ?? 0), !$isLine);
        if (!$place) {
            continue;
        }
        $centre = $place['point'];
        $perLng = 111320 * max(cos(deg2rad($centre[0])), 0.01);
        $width = max(0.5, min(12.0, (float) ($gate['width'] ?? 2.4)));
        [$dx, $dy] = $place['dir'];
        $half = $width / 2;
        $start = [$centre[0] - ($dy * $half) / $perLat, $centre[1] - ($dx * $half) / $perLng];
        $end = [$centre[0] + ($dy * $half) / $perLat, $centre[1] + ($dx * $half) / $perLng];
        $hinge = ($gate['hinge'] ?? 'left') === 'right' ? $end : $start;

        // The left side of the edge, and the side the leaf swings to.
        $leftLat = $centre[0] - ($dy * 0.6) / $perLat;
        $leftLng = $centre[1] + ($dx * 0.6) / $perLng;
        $insideLeft = $isLine ? true : point_in_polygon($leftLat, $leftLng, $points);
        $swingIn = ($gate['swing'] ?? 'in') !== 'out';
        $swingLeft = $swingIn === $insideLeft;
        $sign = $swingLeft ? 1.0 : -1.0;

        $steps = 12;
        $arc = [];
        for ($i = 0; $i <= $steps; $i += 1) {
            $angle = (M_PI / 2) * ($i / $steps) * $sign;
            $cos = cos($angle);
            $sin = sin($angle);
            $x = ($dx * $cos - $dy * $sin) * $width;
            $y = ($dx * $sin + $dy * $cos) * $width;
            $arc[] = $toXY([$hinge[0] + $y / $perLat, $hinge[1] + $x / $perLng]);
        }

        $openA = $toXY($start);
        $openB = $toXY($end);
        $hingeXY = $toXY($hinge);
        $tipXY = $arc[count($arc) - 1];
        $path = '';
        foreach ($arc as $index => $point) {
            $path .= ($index === 0 ? 'M' : ' L')
                . number_format($point[0], 1, '.', '') . ' '
                . number_format($point[1], 1, '.', '');
        }
        $num = static fn (float $value): string => number_format($value, 1, '.', '');

        $out .= '  <g data-role="gate" data-width="' . number_format($width, 2, '.', '') . '"'
            . ' data-swing="' . ($swingIn ? 'in' : 'out') . '"'
            . ' data-hinge="' . ((($gate['hinge'] ?? 'left') === 'right') ? 'right' : 'left') . '">' . "\n"
            . '    <line x1="' . $num($openA[0]) . '" y1="' . $num($openA[1]) . '" x2="' . $num($openB[0]) . '" y2="' . $num($openB[1]) . '" stroke="' . $color . '" stroke-width="5" stroke-linecap="round" />' . "\n"
            . '    <line x1="' . $num($hingeXY[0]) . '" y1="' . $num($hingeXY[1]) . '" x2="' . $num($tipXY[0]) . '" y2="' . $num($tipXY[1]) . '" stroke="' . $color . '" stroke-width="3" stroke-linecap="round" />' . "\n"
            . '    <path d="' . $path . '" fill="none" stroke="' . $color . '" stroke-width="1.5" stroke-dasharray="5 4" />' . "\n"
            . '  </g>' . "\n";
    }
    return $out;
}

/**
 * Build the stored SVG overlay. WGS84 coordinates live in data-latlng.
 */
function build_feature_svg(
    string $name,
    string $category,
    string $color,
    array $points,
    bool $isLine,
    string $cropType = '',
    string $fenceType = '',
    array $gates = []
): string {
    $norm = svg_normalizer($points);
    $xy = [];
    $latlng = [];
    foreach ($points as $point) {
        [$x, $y] = $norm['toXY']($point);
        $xy[] = number_format($x, 1, '.', '') . ',' . number_format($y, 1, '.', '');
        $latlng[] = number_format((float) $point[0], 7, '.', '') . ',' . number_format((float) $point[1], 7, '.', '');
    }

    $width = $norm['width'];
    $height = $norm['height'];
    $xyAttr = implode(' ', $xy);
    $latlngAttr = implode(' ', $latlng);
    $safeName = escape_xml($name);
    $safeCategory = escape_xml($category);
    $safeCrop = escape_xml($cropType);
    $safeFence = escape_xml($fenceType);
    $geometry = $isLine ? 'line' : 'polygon';
    $dash = $isLine ? fence_dash_pattern($fenceType) : '0';
    $dashAttr = $dash !== '0' ? ' stroke-dasharray="' . $dash . '"' : '';

    if ($isLine) {
        $shape = '<polyline data-role="feature" data-latlng="' . $latlngAttr . '" points="' . $xyAttr . '" fill="none" stroke="' . $color . '" stroke-width="4" stroke-linecap="round" stroke-linejoin="round"' . $dashAttr . ' />';
    } else {
        $shape = '<polygon data-role="feature" data-latlng="' . $latlngAttr . '" points="' . $xyAttr . '" fill="' . $color . '" fill-opacity="0.32" stroke="' . $color . '" stroke-width="3" stroke-linejoin="round" />';
    }

    $gatesSvg = gate_svg($points, $gates, $norm['toXY'], $isLine, $color);

    return <<<SVG
<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 {$width} {$height}" width="{$width}" height="{$height}" data-crs="WGS84" data-category="{$safeCategory}" data-geometry="{$geometry}" data-crop-type="{$safeCrop}" data-fence-type="{$safeFence}" data-feature-name="{$safeName}">
  <title>{$safeName}</title>
  {$shape}
{$gatesSvg}</svg>

SVG;
}

/** True when two flat segments touch or cross, within a small tolerance. */
function segments_touch_xy(array $a, array $b, array $c, array $d): bool
{
    $eps = 1e-9;
    $cross = static fn (array $p, array $q, array $r): float => ($q[0] - $p[0]) * ($r[1] - $p[1]) - ($q[1] - $p[1]) * ($r[0] - $p[0]);
    $onSegment = static fn (array $p, array $q, array $r): bool => $r[0] >= min($p[0], $q[0]) - $eps && $r[0] <= max($p[0], $q[0]) + $eps
        && $r[1] >= min($p[1], $q[1]) - $eps && $r[1] <= max($p[1], $q[1]) + $eps;
    $d1 = $cross($a, $b, $c);
    $d2 = $cross($a, $b, $d);
    $d3 = $cross($c, $d, $a);
    $d4 = $cross($c, $d, $b);
    if ((($d1 > $eps && $d2 < -$eps) || ($d1 < -$eps && $d2 > $eps))
        && (($d3 > $eps && $d4 < -$eps) || ($d3 < -$eps && $d4 > $eps))) {
        return true;
    }
    return (abs($d1) <= $eps && $onSegment($a, $b, $c))
        || (abs($d2) <= $eps && $onSegment($a, $b, $d))
        || (abs($d3) <= $eps && $onSegment($c, $d, $a))
        || (abs($d4) <= $eps && $onSegment($c, $d, $b));
}

/** The closest distance in metres from a point to the edges of a polygon. */
function point_polygon_distance_m(float $lat, float $lng, array $points): float
{
    $count = count($points);
    if ($count < 2) {
        return INF;
    }
    [$lat0, $lng0] = $points[0];
    $perLng = 111320 * max(cos(deg2rad((float) $lat0)), 0.01);
    $perLat = 110574.0;
    $px = ((float) $lng - (float) $lng0) * $perLng;
    $py = ((float) $lat - (float) $lat0) * $perLat;
    $best = INF;
    $edges = $count;
    for ($i = 0; $i < $edges; $i += 1) {
        $a = $points[$i];
        $b = $points[($i + 1) % $count];
        $ax = ((float) $a[1] - (float) $lng0) * $perLng;
        $ay = ((float) $a[0] - (float) $lat0) * $perLat;
        $bx = ((float) $b[1] - (float) $lng0) * $perLng;
        $by = ((float) $b[0] - (float) $lat0) * $perLat;
        $dx = $bx - $ax;
        $dy = $by - $ay;
        $lengthSq = $dx * $dx + $dy * $dy;
        $t = $lengthSq > 0 ? max(0.0, min(1.0, (($px - $ax) * $dx + ($py - $ay) * $dy) / $lengthSq)) : 0.0;
        $distance = hypot($px - ($ax + $dx * $t), $py - ($ay + $dy * $t));
        if ($distance < $best) {
            $best = $distance;
        }
    }
    return $best;
}

/**
 * The reason a shape cannot be saved, or null when it is sound.
 * The shape needs enough points, points that are not too close, no crossing
 * edges and, for an area, some surface size. Points are [lat, lng].
 */
function shape_problem(array $points, bool $ring = true): ?string
{
    $minimum = $ring ? 3 : 2;
    if (count($points) < $minimum) {
        return $ring ? 'An area needs at least 3 points.' : 'A fence needs at least 2 points.';
    }
    $lat0 = null;
    $lng0 = null;
    foreach ($points as $point) {
        if (!is_array($point) || count($point) < 2 || !is_numeric($point[0]) || !is_numeric($point[1])) {
            return 'A point has no place on the map.';
        }
        if ($lat0 === null) {
            $lat0 = (float) $point[0];
            $lng0 = (float) $point[1];
        }
    }
    $perLng = 111320 * max(cos(deg2rad((float) $lat0)), 0.01);
    $perLat = 110574.0;
    $xy = [];
    foreach ($points as $point) {
        $xy[] = [((float) $point[1] - (float) $lng0) * $perLng, ((float) $point[0] - (float) $lat0) * $perLat];
    }
    $count = count($xy);
    for ($i = 0; $i < $count; $i += 1) {
        for ($j = $i + 1; $j < $count; $j += 1) {
            if (hypot($xy[$j][0] - $xy[$i][0], $xy[$j][1] - $xy[$i][1]) <= 0.05) {
                return 'Two points are too close together. Move them apart or remove one.';
            }
        }
    }
    $edges = $ring ? $count : $count - 1;
    for ($i = 0; $i < $edges; $i += 1) {
        $a = $xy[$i];
        $b = $xy[($i + 1) % $count];
        for ($j = $i + 1; $j < $edges; $j += 1) {
            $adjacent = $ring ? ($j === $i + 1 || ($i === 0 && $j === $edges - 1)) : ($j === $i + 1);
            if ($adjacent) {
                continue;
            }
            if (segments_touch_xy($a, $b, $xy[$j], $xy[($j + 1) % $count])) {
                return $ring
                    ? 'Two edges cross. Move a point to fix the shape.'
                    : 'The fence line crosses itself. Move a point to fix the line.';
            }
        }
    }
    if ($ring && polygon_area_sqm($points) < 0.01) {
        return 'The area has no size. Move a point to make a shape.';
    }
    return null;
}

/** Small ring of positions around a centroid, so markers do not stack. */
function spread_position(array $center, int $index, int $total, float $radiusMetres = 22.0): array
{
    if ($total <= 1) {
        return [$center[0], $center[1]];
    }
    $angle = (M_PI * 2 * $index) / $total - M_PI / 2;
    $dLat = (cos($angle) * $radiusMetres) / 111320;
    $dLng = (sin($angle) * $radiusMetres) / (111320 * max(cos(deg2rad($center[0])), 0.01));
    return [$center[0] + $dLat, $center[1] + $dLng];
}
