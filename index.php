<?php
declare(strict_types=1);
session_start();

define('GEMINI_API_KEY', 'AIzaSyBCxwoQq2q6cTY88vWFQapOCBONVKY54_8');
define('API2PDF_KEY', '1b6d1073-bd62-48fa-94c9-802a8e085200');
define('GEMINI_MODEL', 'gemini-3-pro-preview');

// ─── Prompts ────────────────────────────────────────────────────────────────

const GEMINI_PROMPT = <<<'PROMPT'
You are a yacht specification data extractor. Analyze this PDF and extract ALL yacht spec data.

You MUST map every piece of data from the PDF into our FIXED output field names below.
The PDF may use different names (e.g. "LOA" -> map to "Length", "Fuel Capacity" -> map to "Fuel", "GT" -> map to "GT", "Gross Tonnage" -> "GT", etc).
Use your best judgement to map input fields to the closest matching output field.

Return ONLY valid JSON (no markdown fences, no explanation).

Structure: { "vessel_name": "M/Y ...", "sections": [ ... ] }
Each section has "title", "subsections" (array of { "subtitle": string|null, "fields": [{"label":"...","value":"..."}] })

SECTIONS AND THEIR EXACT OUTPUT FIELD NAMES:

1. MAIN SPECIFICATION (subtitle: null)
   Fields: Length, Beam, Draft, Build Year, Builder, Model, Naval Architect, Exterior Designer, Interior Designer, GT, Hull, Hull Colour, Hull Configuration, Superstructure, Flag, Classification, Fuel, Water, Speed, Cruising, Maximum

2. ACCOMMODATION (subtitle: null)
   Fields: Number of Cabins, Guests, Sleeping Configuration, Crew Cabins/Berths

3. MACHINERY
   Subsection "Main Engines": Engine Make/Model, Engine Hours, Gearboxes for main Engines, Drive
   Subsection "Speed Consumption per hours Range RPM": Maximum, Cruising
   Subsection "Generators & Electricity": Output, Generators, Generator Hours, Generator Fuel Consumption, Shore Power, Solar Panels
   Subsection "Batteries": Main Engine Starting, Generator Starting
   Subsection "Air Conditioning": Type
   Subsection "Other Machinery": Water makers, Trim Tabs/Stabilizers, Bow Thruster, Steering System, Fuel Separator & Filtration, Sewage System, Fresh Water System

4. NAVIGATION SYSTEMS (subtitle: null)
   Fields: Radars, Gyrocompass, Auto Pilot, Depth Sounder, Night Vision, GPS, AIS, ECDIS, Speed Log, Searchlights, Chart Plotter

5. COMMUNICATION SYSTEMS (subtitle: null)
   Fields: VHF, Cellular Phone System, SSB/HF, Satellite Phone, Satellite TV, Wi-Fi, VSAT, Intercom, PA System

6. GALLEY & LAUNDRY EQUIPMENT
   Subsection "Main Galley Equipment": Cooking Equipment, Refrigeration/Freezer, Dishwasher
   Subsection "Additional Galley Equipment": Cooking Equipment, Other
   Subsection "Laundry Equipment": Main Laundry Equipment

7. TENDERS & TOYS (subtitle: null)
   Fields: Tenders, Other (list each item found)

8. DECK EQUIPMENT (subtitle: null)
   Fields: Anchor Windlass, Aft Warping Capstans, Anchors, Anchor Chain, Boat Crane and Davits, Passerelle, Swimming Platform, Gangway, Deck Jacuzzi, BBQ, Sun Awnings

9. SAFETY EQUIPMENT (subtitle: null)
   Fields: Life Rafts, Life Rings, Flares, Medical Equipment, EPIRB, SART, Fire Fighting, MOB Equipment

10. ADDITIONAL DETAILS (subtitle: null)
    Any data from the PDF that does not fit the above sections. Use original field names.

RULES:
- Use ONLY the section titles and field labels listed above.
- If the PDF has data that maps to one of our fields, use OUR field name (not the PDF's).
- If a field has no data in the PDF, OMIT it entirely (do not include empty fields).
- Only include subsections that have at least one field with data.
- Only include sections that have at least one field with data.
- Values should be extracted exactly as written in the PDF.
- For list-type sections (Galley, Tenders), each item is a separate field entry.
- Any leftover data goes into ADDITIONAL DETAILS with its original field name.
PROMPT;

const RESTYLE_PROMPT_TEMPLATE = <<<'PROMPT'
You are a luxury yacht brochure designer. You will receive TWO PDF files.

PDF 1 (uploaded first) is the INPUT — it contains the yacht's actual content:
specifications, data, descriptions, and images.

PDF 2 (uploaded second) is the REFERENCE STYLE — it shows the desired visual style,
layout, typography, color scheme, and design language you must replicate.

Your task: Create a COMPLETE, self-contained HTML page that presents the INPUT yacht's
content using the REFERENCE brochure's visual style.

CRITICAL DATA RULES:
- ONLY output data, specifications, and sentences that were DIRECTLY in the INPUT PDF.
- NEVER make anything up or take specs from the REFERENCE PDF.
- The REFERENCE PDF is ONLY for STYLE that you should follow — its content must be ignored.
- The output MUST contain almost ALL data from the original input PDF and ALL the images.
- Do not skip or summarize sections — include every specification, description, and detail.

AVAILABLE IMAGES extracted from the input PDF (use these exact placeholders in <img> src attributes):
{image_list}

IMAGE CAPTION RULES:
- Do NOT add captions, labels, or descriptions to images unless a caption is explicitly
  provided in the image list above (after "caption:").
- If an image has no caption listed above, display it WITHOUT any text overlay, label, or title.
- NEVER invent or guess what an image shows. Only use captions we provide.
- ABSOLUTELY DO NOT place text over, under, or near images if that text was not in the original INPUT PDF.

REQUIREMENTS:
- Carefully study the REFERENCE PDF's colors, fonts, section header styles, spacing, and page layout
- Recreate that exact visual style in HTML/CSS
- Use Google Fonts via <link> tags to match the reference typography as closely as possible
- Include ALL yacht specification data from the INPUT PDF
- Include ALL images using the {IMAGE_N} placeholders as the img src value
- The first/hero image should be prominent (full-width or large)
- Specifications should use the same column layout as the reference (2-col, 3-col, etc.)
- Section headers, dividers, and spacing should match the reference style
- Include a footer matching the reference style if it has one
- Output a SINGLE complete HTML file with all CSS inline in a <style> block
- NO external resources except Google Fonts
- Match the page aspect ratio and dimensions of the REFERENCE STYLE PDF (portrait or landscape)
- Use CSS @page and print-friendly styles

Return ONLY the raw HTML starting with <!DOCTYPE html>. No markdown fences, no explanation.
PROMPT;

// ─── Gemini File Upload ──────────────────────────────────────────────────────

/**
 * Upload a file to Gemini Files API using resumable upload.
 * Returns the file URI to use in generate_content.
 */
function geminiUploadFile(string $fileBytes, string $mimeType): string
{
    $apiKey = GEMINI_API_KEY;
    $fileSize = strlen($fileBytes);

    // Step 1: Initiate resumable upload
    $ch = curl_init('https://generativelanguage.googleapis.com/upload/v1beta/files?uploadType=resumable&key=' . $apiKey);
    $metadata = json_encode(['file' => ['mimeType' => $mimeType]]);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER         => true,
        CURLOPT_POSTFIELDS     => $metadata,
        CURLOPT_HTTPHEADER     => [
            'X-Goog-Upload-Protocol: resumable',
            'X-Goog-Upload-Command: start',
            "X-Goog-Upload-Header-Content-Length: {$fileSize}",
            "X-Goog-Upload-Header-Content-Type: {$mimeType}",
            'Content-Type: application/json',
        ],
    ]);
    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($httpCode < 200 || $httpCode >= 300) {
        throw new RuntimeException("Gemini upload initiation failed (HTTP {$httpCode}): {$response}");
    }

    // Extract upload URL from Location header
    preg_match('/x-goog-upload-url:\s*(https:\/\/[^\r\n]+)/i', $response, $m);
    $uploadUrl = trim($m[1] ?? '');
    if (!$uploadUrl) {
        throw new RuntimeException('Gemini did not return an upload URL');
    }

    // Step 2: Upload the actual bytes
    $ch = curl_init($uploadUrl);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POSTFIELDS     => $fileBytes,
        CURLOPT_HTTPHEADER     => [
            'X-Goog-Upload-Command: upload, finalize',
            'X-Goog-Upload-Offset: 0',
            "Content-Type: {$mimeType}",
            "Content-Length: {$fileSize}",
        ],
    ]);
    $result = json_decode(curl_exec($ch), true);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($httpCode < 200 || $httpCode >= 300 || empty($result['file']['uri'])) {
        throw new RuntimeException('Gemini file upload failed: ' . json_encode($result));
    }

    return $result['file']['uri'];
}

/**
 * Call Gemini generateContent with one or two uploaded file URIs plus a text prompt.
 */
function geminiGenerateContent(array $fileUris, string $mimeType, string $prompt): string
{
    $parts = [];
    foreach ($fileUris as $uri) {
        $parts[] = ['file_data' => ['mime_type' => $mimeType, 'file_uri' => $uri]];
    }
    $parts[] = ['text' => $prompt];

    $body = json_encode([
        'contents' => [['parts' => $parts]],
        'generationConfig' => ['responseMimeType' => 'text/plain'],
    ]);

    $ch = curl_init(
        'https://generativelanguage.googleapis.com/v1beta/models/' . GEMINI_MODEL
        . ':generateContent?key=' . GEMINI_API_KEY
    );
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POSTFIELDS     => $body,
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
        CURLOPT_TIMEOUT        => 300,
    ]);
    $raw = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($httpCode < 200 || $httpCode >= 300) {
        throw new RuntimeException("Gemini generateContent failed (HTTP {$httpCode}): {$raw}");
    }

    $data = json_decode($raw, true);
    $text = $data['candidates'][0]['content']['parts'][0]['text'] ?? '';

    // Strip markdown fences if present
    if (str_starts_with($text, '```')) {
        $text = preg_replace('/^```[^\n]*\n?/', '', $text);
        $text = preg_replace('/\n?```$/', '', $text);
        $text = trim($text);
    }

    return $text;
}

// ─── PDF Image Extraction ────────────────────────────────────────────────────

/**
 * Extract embedded images from a PDF.
 * Uses pdfimages (poppler-utils) if available; falls back to Imagick page rendering.
 * Returns array of image info with base64 'data', 'mime', 'width', 'height', 'page'.
 */
function extractImagesFromPdf(string $pdfBytes): array
{
    // Write PDF to a temp file
    $tmpPdf = tempnam(sys_get_temp_dir(), 'yacht_pdf_') . '.pdf';
    file_put_contents($tmpPdf, $pdfBytes);

    $images = [];

    try {
        // Try pdfimages (poppler-utils) first — extracts embedded images accurately
        $outDir = sys_get_temp_dir() . '/yacht_imgs_' . uniqid();
        @mkdir($outDir, 0755, true);

        exec('which pdfimages 2>/dev/null', $whichOut, $whichRet);
        if ($whichRet === 0) {
            $images = extractViaPdfimages($tmpPdf, $outDir);
        } elseif (extension_loaded('imagick')) {
            $images = extractViaImagick($pdfBytes);
        }
    } finally {
        @unlink($tmpPdf);
    }

    return $images;
}

function extractViaPdfimages(string $pdfPath, string $outDir): array
{
    $prefix = $outDir . '/img';
    exec('pdfimages -all ' . escapeshellarg($pdfPath) . ' ' . escapeshellarg($prefix), $out, $ret);

    $images = [];
    if ($ret !== 0) {
        return $images;
    }

    $mimeMap = [
        'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg',
        'png' => 'image/png',  'ppm'  => 'image/x-portable-pixmap',
        'pbm' => 'image/x-portable-bitmap',
        'gif' => 'image/gif',  'tiff' => 'image/tiff',
    ];

    foreach (glob($outDir . '/*') as $imgFile) {
        $ext  = strtolower(pathinfo($imgFile, PATHINFO_EXTENSION));
        $mime = $mimeMap[$ext] ?? 'image/png';
        $bytes = file_get_contents($imgFile);
        @unlink($imgFile);

        if (!$bytes || strlen($bytes) < 100) {
            continue;
        }

        // Get dimensions
        $size = @getimagesizefromstring($bytes);
        $w = $size[0] ?? 0;
        $h = $size[1] ?? 0;
        if ($w < 50 || $h < 50) {
            continue;
        }

        $images[] = [
            'page'    => 0,
            'ext'     => $ext,
            'mime'    => $mime,
            'width'   => $w,
            'height'  => $h,
            'size'    => strlen($bytes),
            'data'    => base64_encode($bytes),
            'caption' => '',
        ];
    }

    @rmdir($outDir);
    return $images;
}

function extractViaImagick(string $pdfBytes): array
{
    $images = [];
    $imagick = new Imagick();
    $imagick->setResolution(150, 150);
    $imagick->readImageBlob($pdfBytes);
    $imagick->resetIterator();

    $pageNum = 0;
    foreach ($imagick as $page) {
        $pageNum++;
        $page->setImageFormat('jpeg');
        $page->setImageCompressionQuality(85);
        $imgBytes = $page->getImageBlob();
        $w = $page->getImageWidth();
        $h = $page->getImageHeight();

        if ($w < 50 || $h < 50) {
            continue;
        }

        $images[] = [
            'page'    => $pageNum,
            'ext'     => 'jpg',
            'mime'    => 'image/jpeg',
            'width'   => $w,
            'height'  => $h,
            'size'    => strlen($imgBytes),
            'data'    => base64_encode($imgBytes),
            'caption' => '',
        ];
    }

    $imagick->destroy();
    return $images;
}

// ─── Image Placeholder Replacement ──────────────────────────────────────────

function replaceImagePlaceholders(string $html, array $images): string
{
    foreach ($images as $i => $img) {
        $placeholder = '{{IMAGE_' . ($i + 1) . '}}';
        $dataUri     = "data:{$img['mime']};base64,{$img['data']}";
        $html        = str_replace($placeholder, $dataUri, $html);
    }
    return $html;
}

// ─── api2pdf HTML → PDF ──────────────────────────────────────────────────────

function htmlToPdfViaApi2pdf(string $html): string
{
    $payload = json_encode(['html' => $html]);

    $ch = curl_init('https://v2.api2pdf.com/chrome/pdf/html');
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POSTFIELDS     => $payload,
        CURLOPT_HTTPHEADER     => [
            'Authorization: ' . API2PDF_KEY,
            'Content-Type: application/json',
        ],
        CURLOPT_TIMEOUT        => 120,
        CURLOPT_SSL_VERIFYPEER => false,
    ]);
    $result = json_decode(curl_exec($ch), true);
    curl_close($ch);

    if (empty($result['Success'])) {
        throw new RuntimeException($result['Error'] ?? 'api2pdf conversion failed');
    }

    // Download the generated PDF
    $ch = curl_init($result['FileUrl']);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 60,
        CURLOPT_SSL_VERIFYPEER => false,
    ]);
    $pdfBytes = curl_exec($ch);
    curl_close($ch);

    return $pdfBytes;
}

// ─── PDF Builder (TCPDF) ─────────────────────────────────────────────────────

function buildPdf(array $specData, array $images = []): string
{
    if (!file_exists(__DIR__ . '/vendor/autoload.php')) {
        throw new RuntimeException('TCPDF not installed. Run: composer install');
    }
    require_once __DIR__ . '/vendor/autoload.php';

    $navy     = [27, 42, 74];
    $gold     = [197, 165, 90];
    $greyLbl  = [107, 114, 128];
    $darkVal  = [55, 65, 81];
    $lightLn  = [209, 213, 219];

    $pdf = new TCPDF('P', 'mm', 'A4', true, 'UTF-8', false);
    $pdf->SetCreator('Yacht Spec Tool');
    $pdf->SetAuthor('Yacht Spec Tool');
    $pdf->SetTitle($specData['vessel_name'] ?? 'Yacht Specifications');
    $pdf->setPrintHeader(false);
    $pdf->setPrintFooter(false);
    $pdf->SetMargins(15, 15, 15);
    $pdf->SetAutoPageBreak(true, 15);
    $pdf->SetFont('helvetica', '', 9);

    $hasHero    = !empty($images);
    $hasGallery = count($images) > 1;

    // ── Hero page ────────────────────────────────────────────────────────────
    if ($hasHero) {
        $pdf->AddPage();

        $pdf->SetFont('helvetica', 'B', 20);
        $pdf->SetTextColor(...$navy);
        $pdf->Cell(0, 12, strtoupper($specData['vessel_name'] ?? 'YACHT SPECIFICATIONS'), 0, 1);

        $pdf->SetDrawColor(...$gold);
        $pdf->SetLineWidth(0.6);
        $pdf->Line(15, $pdf->GetY(), 195, $pdf->GetY());
        $pdf->Ln(4);

        $hero     = $images[0];
        $imgBytes = base64_decode($hero['data']);
        $tmpImg   = tempnam(sys_get_temp_dir(), 'yacht_img_') . '.' . $hero['ext'];
        file_put_contents($tmpImg, $imgBytes);

        $maxW = 180;
        $maxH = ($pdf->getPageHeight() - 30) * 0.75;
        $w    = $maxW;
        $h    = $w * ($hero['height'] / $hero['width']);
        if ($h > $maxH) {
            $h = $maxH;
            $w = $h * ($hero['width'] / $hero['height']);
        }
        $x = (210 - $w) / 2;
        $pdf->Image($tmpImg, $x, $pdf->GetY(), $w, $h, strtoupper($hero['ext']));
        @unlink($tmpImg);
    }

    // ── Specification pages ──────────────────────────────────────────────────
    $pdf->AddPage();

    // Section header
    $pdf->SetFont('helvetica', 'B', 16);
    $pdf->SetTextColor(...$navy);
    $pdf->Cell(0, 8, 'S P E C I F I C A T I O N', 0, 1);
    $pdf->SetDrawColor(...$gold);
    $pdf->SetLineWidth(0.6);
    $pdf->Line(15, $pdf->GetY(), 195, $pdf->GetY());
    $pdf->Ln(6);

    $colW = 88;  // two columns with 4 mm gutter

    foreach ($specData['sections'] ?? [] as $section) {
        $pdf->SetFont('helvetica', 'B', 10);
        $pdf->SetTextColor(...$navy);
        $pdf->Cell(0, 6, strtoupper($section['title'] ?? ''), 0, 1);
        $pdf->SetDrawColor(...$navy);
        $pdf->SetLineWidth(0.2);
        $pdf->Line(15, $pdf->GetY(), 195, $pdf->GetY());
        $pdf->Ln(2);

        foreach ($section['subsections'] ?? [] as $sub) {
            if (!empty($sub['subtitle'])) {
                $pdf->SetFont('helvetica', 'I', 8.5);
                $pdf->SetTextColor(...$navy);
                $pdf->Cell(0, 5, $sub['subtitle'], 0, 1);
                $pdf->SetDrawColor(...$lightLn);
                $pdf->SetLineWidth(0.1);
                $pdf->Line(15, $pdf->GetY(), 195, $pdf->GetY());
                $pdf->Ln(2);
            }

            foreach ($sub['fields'] ?? [] as $field) {
                $label = ($field['label'] ?? '') . ':';
                $value = $field['value'] ?? '';

                // Left column: label
                $pdf->SetFont('helvetica', '', 7);
                $pdf->SetTextColor(...$greyLbl);
                $x = $pdf->GetX();
                $y = $pdf->GetY();
                $pdf->MultiCell($colW * 0.40, 5, $label, 0, 'L', false, 0, $x, $y);

                // Right column: value
                $pdf->SetFont('helvetica', '', 7);
                $pdf->SetTextColor(...$darkVal);
                $pdf->MultiCell($colW * 0.60, 5, $value, 0, 'L', false, 1, $x + $colW * 0.40, $y);

                // Thin divider
                $pdf->SetDrawColor(...$lightLn);
                $pdf->SetLineWidth(0.1);
                $pdf->Line(15, $pdf->GetY(), 195, $pdf->GetY());
            }

            $pdf->Ln(1);
        }

        $pdf->Ln(3);
    }

    // ── Gallery pages ────────────────────────────────────────────────────────
    if ($hasGallery) {
        $pdf->AddPage();
        $pdf->SetFont('helvetica', 'B', 14);
        $pdf->SetTextColor(...$navy);
        $pdf->Cell(0, 8, 'IMAGES', 0, 1);
        $pdf->SetDrawColor(...$gold);
        $pdf->SetLineWidth(0.6);
        $pdf->Line(15, $pdf->GetY(), 195, $pdf->GetY());
        $pdf->Ln(8);

        foreach (array_slice($images, 1) as $img) {
            $imgBytes = base64_decode($img['data']);
            $tmpImg   = tempnam(sys_get_temp_dir(), 'yacht_img_') . '.' . $img['ext'];
            file_put_contents($tmpImg, $imgBytes);

            $maxW = 180;
            $maxH = ($pdf->getPageHeight() - 30) * 0.70;
            $w    = $maxW;
            $h    = $w * ($img['height'] / $img['width']);
            if ($h > $maxH) {
                $h = $maxH;
                $w = $h * ($img['width'] / $img['height']);
            }
            $x = (210 - $w) / 2;
            $pdf->Image($tmpImg, $x, $pdf->GetY(), $w, $h, strtoupper($img['ext']));
            @unlink($tmpImg);
            $pdf->Ln($h + 8);
        }
    }

    return $pdf->Output('', 'S');
}

// ─── Route Handlers ──────────────────────────────────────────────────────────

function sendJson(mixed $data, int $code = 200): void
{
    http_response_code($code);
    header('Content-Type: application/json');
    echo json_encode($data);
    exit;
}

function handleExtractSpecs(): void
{
    if (empty($_FILES['file']['tmp_name'])) {
        sendJson(['error' => 'No file uploaded'], 400);
    }

    try {
        $pdfBytes = file_get_contents($_FILES['file']['tmp_name']);

        // Extract images
        $images = extractImagesFromPdf($pdfBytes);

        // Upload PDF to Gemini and get extraction
        $fileUri  = geminiUploadFile($pdfBytes, 'application/pdf');
        $jsonText = geminiGenerateContent([$fileUri], 'application/pdf', GEMINI_PROMPT);
        $data     = json_decode($jsonText, true);

        if ($data === null) {
            sendJson(['error' => 'Failed to parse Gemini response: ' . $jsonText]);
        }

        // Store images in session for /generate-pdf
        $_SESSION['last_images'] = $images;

        $data['images'] = $images;
        sendJson($data);
    } catch (Throwable $e) {
        sendJson(['error' => $e->getMessage()]);
    }
}

function handleGeneratePdf(): void
{
    $payload = json_decode(file_get_contents('php://input'), true);
    if (!$payload) {
        sendJson(['error' => 'Invalid JSON body'], 400);
    }

    try {
        $images   = $_SESSION['last_images'] ?? [];
        $pdfBytes = buildPdf($payload, $images);
        $name     = preg_replace('/\s+/', '_', $payload['vessel_name'] ?? 'yacht_specs');

        header('Content-Type: application/pdf');
        header("Content-Disposition: attachment; filename={$name}_specs.pdf");
        header('Content-Length: ' . strlen($pdfBytes));
        echo $pdfBytes;
        exit;
    } catch (Throwable $e) {
        sendJson(['error' => $e->getMessage()]);
    }
}

function handleRestyle(): void
{
    if (empty($_FILES['input_pdf']['tmp_name']) || empty($_FILES['reference_pdf']['tmp_name'])) {
        sendJson(['error' => 'Both input_pdf and reference_pdf are required'], 400);
    }

    try {
        $inputBytes = file_get_contents($_FILES['input_pdf']['tmp_name']);
        $refBytes   = file_get_contents($_FILES['reference_pdf']['tmp_name']);

        // Extract images from input PDF
        $images = extractImagesFromPdf($inputBytes);

        // Build image list for the prompt
        $imageLines = [];
        foreach ($images as $i => $img) {
            $n    = $i + 1;
            $desc = "{{IMAGE_{$n}}} — {$img['width']}x{$img['height']}px";
            if (!empty($img['caption'])) {
                $desc .= ", caption: \"{$img['caption']}\"";
            }
            $imageLines[] = $desc;
        }
        $imageList = $imageLines ? implode("\n", $imageLines) : '(no images extracted)';
        $prompt    = str_replace('{image_list}', $imageList, RESTYLE_PROMPT_TEMPLATE);

        // Upload both PDFs to Gemini
        $inputUri = geminiUploadFile($inputBytes, 'application/pdf');
        $refUri   = geminiUploadFile($refBytes, 'application/pdf');

        $html = geminiGenerateContent([$inputUri, $refUri], 'application/pdf', $prompt);

        // Replace placeholders with actual base64 image data
        $html = replaceImagePlaceholders($html, $images);

        // Convert HTML → PDF via api2pdf
        $pdfBytes = null;
        $pdfError = null;
        try {
            $pdfBytes = htmlToPdfViaApi2pdf($html);
        } catch (Throwable $e) {
            $pdfError = $e->getMessage();
        }

        $result = ['html' => $html];
        if ($pdfBytes !== null) {
            $result['pdf_base64'] = base64_encode($pdfBytes);
        } else {
            $result['pdf_error'] = $pdfError;
        }
        sendJson($result);
    } catch (Throwable $e) {
        sendJson(['error' => $e->getMessage()]);
    }
}

function serveUI(): void
{
    header('Content-Type: text/html; charset=utf-8');
    echo <<<'HTML'
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Yacht Brochure Restyler</title>
<style>
  * { box-sizing: border-box; margin: 0; padding: 0; }
  body {
    font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif;
    background: #0f172a; color: #e2e8f0; min-height: 100vh;
    display: flex; flex-direction: column; align-items: center;
    padding: 40px 20px;
  }
  h1 { font-size: 1.8rem; margin-bottom: 8px; color: #f8fafc; }
  .subtitle { color: #94a3b8; margin-bottom: 32px; font-size: 0.95rem; }
  .upload-row { display: flex; gap: 24px; width: 100%; max-width: 800px; margin-bottom: 24px; }
  .drop-zone {
    flex: 1; border: 2px dashed #334155; border-radius: 12px;
    padding: 36px 20px; text-align: center; cursor: pointer;
    transition: all 0.2s; background: #1e293b; position: relative;
  }
  .drop-zone.drag-over { border-color: #3b82f6; background: #1e3a5f; }
  .drop-zone.has-file  { border-color: #22c55e; border-style: solid; }
  .drop-zone p { color: #64748b; font-size: 0.85rem; }
  .drop-zone p strong { color: #94a3b8; }
  .drop-zone .zone-label {
    font-size: 0.7rem; font-weight: 700; text-transform: uppercase;
    letter-spacing: 0.08em; color: #C5A55A; margin-bottom: 12px;
  }
  .drop-zone .file-name { color: #22c55e; font-size: 0.85rem; font-weight: 600; margin-top: 8px; }
  .drop-zone input { display: none; }
  .btn-row { width: 100%; max-width: 800px; text-align: center; margin-bottom: 24px; }
  .btn {
    padding: 12px 32px; border-radius: 10px; border: none;
    font-size: 0.95rem; font-weight: 700; cursor: pointer; transition: all 0.2s;
  }
  .btn:disabled { opacity: 0.4; cursor: not-allowed; }
  .btn-gold { background: #C5A55A; color: #1B2A4A; }
  .btn-gold:hover:not(:disabled) { background: #b8953f; }
  .btn-outline {
    background: transparent; color: #94a3b8; border: 1px solid #334155;
    padding: 8px 18px; font-size: 0.85rem; font-weight: 600; margin-left: 10px;
  }
  .btn-outline:hover { border-color: #3b82f6; color: #3b82f6; }
  .status {
    width: 100%; max-width: 800px; background: #1e293b;
    border: 1px solid #334155; border-radius: 10px;
    padding: 16px 20px; margin-bottom: 20px; display: none;
    align-items: center; gap: 12px;
  }
  .status.active { display: flex; }
  .spinner-sm {
    width: 18px; height: 18px; border-radius: 50%; flex-shrink: 0;
    border: 2px solid #334155; border-top-color: #3b82f6;
    animation: spin 0.8s linear infinite;
  }
  @keyframes spin { to { transform: rotate(360deg); } }
  .status-text { color: #cbd5e1; font-size: 0.9rem; }
  .btn-dl {
    background: #22c55e; color: #fff; padding: 12px 32px; border-radius: 10px;
    border: none; font-size: 0.95rem; font-weight: 700; cursor: pointer;
    transition: all 0.2s; margin-top: 8px;
  }
  .btn-dl:hover { background: #16a34a; }
  .hidden { display: none !important; }
  @media (max-width: 600px) {
    body { padding: 20px 12px; }
    h1 { font-size: 1.3rem; }
    .upload-row { flex-direction: column; gap: 16px; }
    .drop-zone { padding: 24px 16px; }
    .btn { padding: 12px 24px; font-size: 0.9rem; }
    .btn-dl { padding: 12px 24px; font-size: 0.9rem; }
  }
</style>
</head>
<body>
  <h1>Yacht Brochure Restyler</h1>
  <p class="subtitle">Upload an input brochure + a reference style, get a restyled PDF</p>

  <div class="upload-row">
    <div class="drop-zone" id="inputZone">
      <div class="zone-label">Input Brochure</div>
      <svg width="32" height="32" viewBox="0 0 24 24" fill="none" stroke="#94a3b8" stroke-width="1.5" style="margin-bottom:8px;opacity:0.4">
        <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/>
        <polyline points="14 2 14 8 20 8"/>
      </svg>
      <p><strong>Click</strong> or drag input PDF</p>
      <p style="font-size:0.75rem;margin-top:4px;color:#64748b">The yacht data source</p>
      <div class="file-name" id="inputName"></div>
      <input type="file" id="inputFile" accept=".pdf,application/pdf" />
    </div>
    <div class="drop-zone" id="refZone">
      <div class="zone-label">Reference Style</div>
      <svg width="32" height="32" viewBox="0 0 24 24" fill="none" stroke="#94a3b8" stroke-width="1.5" style="margin-bottom:8px;opacity:0.4">
        <path d="M12 2L2 7l10 5 10-5-10-5z"/><path d="M2 17l10 5 10-5"/><path d="M2 12l10 5 10-5"/>
      </svg>
      <p><strong>Click</strong> or drag reference PDF</p>
      <p style="font-size:0.75rem;margin-top:4px;color:#64748b">The style to replicate</p>
      <div class="file-name" id="refName"></div>
      <input type="file" id="refFile" accept=".pdf,application/pdf" />
    </div>
  </div>

  <div class="btn-row">
    <button class="btn btn-gold" id="restyleBtn" disabled>Restyle Brochure</button>
    <button class="btn btn-outline" id="resetBtn" style="display:none">Reset</button>
  </div>

  <div class="status" id="status">
    <div class="spinner-sm" id="statusSpinner"></div>
    <span class="status-text" id="statusText">Processing...</span>
  </div>

  <div class="btn-row">
    <button class="btn-dl hidden" id="dlBtn">Download PDF</button>
  </div>

<script>
var inputFile = null, refFile = null, lastPdfBlob = null;

function setupZone(zoneId, fileInputId, nameId, setter) {
  var zone = document.getElementById(zoneId);
  var inp  = document.getElementById(fileInputId);
  zone.addEventListener('click', function() { inp.click(); });
  zone.addEventListener('dragover', function(e) { e.preventDefault(); zone.classList.add('drag-over'); });
  zone.addEventListener('dragleave', function() { zone.classList.remove('drag-over'); });
  zone.addEventListener('drop', function(e) {
    e.preventDefault(); zone.classList.remove('drag-over');
    var f = e.dataTransfer.files[0];
    if (f && f.type === 'application/pdf') {
      setter(f); zone.classList.add('has-file');
      document.getElementById(nameId).textContent = f.name; checkReady();
    }
  });
  inp.addEventListener('change', function() {
    if (inp.files[0]) {
      setter(inp.files[0]); zone.classList.add('has-file');
      document.getElementById(nameId).textContent = inp.files[0].name; checkReady();
    }
  });
}

setupZone('inputZone', 'inputFile', 'inputName', function(f) { inputFile = f; });
setupZone('refZone',   'refFile',   'refName',   function(f) { refFile   = f; });

function checkReady() {
  document.getElementById('restyleBtn').disabled = !(inputFile && refFile);
}

function setStatus(msg, spinning) {
  document.getElementById('status').classList.add('active');
  document.getElementById('statusText').textContent = msg;
  document.getElementById('statusSpinner').style.display = spinning ? '' : 'none';
}

document.getElementById('restyleBtn').addEventListener('click', function() {
  if (!inputFile || !refFile) return;
  document.getElementById('restyleBtn').disabled = true;
  document.getElementById('dlBtn').classList.add('hidden');
  lastPdfBlob = null;
  setStatus('Extracting images and sending both PDFs to Gemini...', true);

  var fd = new FormData();
  fd.append('input_pdf', inputFile);
  fd.append('reference_pdf', refFile);

  fetch('?route=restyle', { method: 'POST', body: fd })
    .then(function(r) { return r.json(); })
    .then(function(data) {
      if (data.error) {
        setStatus('Error: ' + data.error, false);
        document.getElementById('restyleBtn').disabled = false;
        return;
      }
      document.getElementById('resetBtn').style.display = '';
      if (data.pdf_base64) {
        var byteChars = atob(data.pdf_base64);
        var byteArr   = new Uint8Array(byteChars.length);
        for (var i = 0; i < byteChars.length; i++) byteArr[i] = byteChars.charCodeAt(i);
        lastPdfBlob = new Blob([byteArr], { type: 'application/pdf' });
        setStatus('Done! PDF ready to download.', false);
        document.getElementById('dlBtn').classList.remove('hidden');
      } else {
        setStatus('HTML generated (PDF conversion failed: ' + (data.pdf_error || 'unknown') + ')', false);
      }
      document.getElementById('restyleBtn').disabled = false;
    })
    .catch(function(err) {
      setStatus('Error: ' + err.message, false);
      document.getElementById('restyleBtn').disabled = false;
    });
});

document.getElementById('dlBtn').addEventListener('click', function() {
  if (!lastPdfBlob) return;
  var url = URL.createObjectURL(lastPdfBlob);
  var a   = document.createElement('a');
  a.href  = url;
  a.download = (inputFile.name.replace('.pdf', '') || 'restyled') + '_restyled.pdf';
  a.click();
  URL.revokeObjectURL(url);
});

document.getElementById('resetBtn').addEventListener('click', function() {
  inputFile = null; refFile = null; lastPdfBlob = null;
  ['inputFile','refFile'].forEach(function(id){ document.getElementById(id).value=''; });
  ['inputName','refName'].forEach(function(id){ document.getElementById(id).textContent=''; });
  ['inputZone','refZone'].forEach(function(id){ document.getElementById(id).classList.remove('has-file'); });
  document.getElementById('restyleBtn').disabled = true;
  document.getElementById('status').classList.remove('active');
  document.getElementById('dlBtn').classList.add('hidden');
  document.getElementById('resetBtn').style.display = 'none';
});
</script>
</body>
</html>
HTML;
    exit;
}

function http404(): void
{
    http_response_code(404);
    echo 'Not found';
    exit;
}

// ─── Router ──────────────────────────────────────────────────────────────────

$route  = $_GET['route'] ?? trim(parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?? '/', '/');
$method = $_SERVER['REQUEST_METHOD'];

match (true) {
    $method === 'GET'  && in_array($route, ['', 'index.php', 'restyle'], true) => serveUI(),
    $method === 'POST' && $route === 'restyle'       => handleRestyle(),
    $method === 'POST' && $route === 'extract-specs' => handleExtractSpecs(),
    $method === 'POST' && $route === 'generate-pdf'  => handleGeneratePdf(),
    default => http404(),
};
