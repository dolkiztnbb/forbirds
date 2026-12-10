"""Animation container bounds and real codecs when the PHP build has WebP mux/demux."""
import json
import os
from pathlib import Path
import shlex
import struct
import subprocess
import tempfile
import unittest

ROOT = Path(__file__).resolve().parents[1]


class AnimationTests(unittest.TestCase):
    def php(self, code, **env):
        result = subprocess.run(shlex.split(os.environ.get('PHP_BIN', 'php')) + ['-r',
            "require 'src/bootstrap.php'; " + code], cwd=ROOT,
            env={**os.environ, **env}, text=True, capture_output=True, timeout=30)
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        return json.loads(result.stdout)

    def available(self):
        return self.php('echo json_encode(\\ForBirds\\ImageAnimation::available());')

    def test_detects_frames_without_requiring_animation_codec(self):
        result = self.php(r'''
            echo json_encode([
                \ForBirds\ImageAnimation::frames('tests/fixtures/moving.gif','image/gif'),
                \ForBirds\ImageAnimation::frames('tests/fixtures/animated.webp','image/webp'),
                \ForBirds\ImageAnimation::frames('public/static/old/title.gif','image/gif'),
                \ForBirds\ImageAnimation::isAnimatedWebp('tests/fixtures/animated.webp')]);
        ''')
        self.assertEqual(result, [2, 2, 1, True])

    def test_rejects_too_many_frames_and_truncated_containers(self):
        gif = (ROOT / 'public/static/old/title.gif').read_bytes()
        frame = gif[13 + 768:-1]
        over_limit = gif[:13 + 768] + frame * 101 + b';'
        webp = (ROOT / 'tests/fixtures/animated.webp').read_bytes()
        at, chunks = 12, []
        while at < len(webp):
            size = int.from_bytes(webp[at + 4:at + 8], 'little')
            chunks.append(webp[at:at + 8 + size + size % 2])
            at += 8 + size + size % 2
        body = b'WEBP' + b''.join(chunk for chunk in chunks if chunk[:4] != b'ANMF')
        body += next(chunk for chunk in chunks if chunk[:4] == b'ANMF') * 101
        over_webp = b'RIFF' + struct.pack('<I', len(body)) + body
        with tempfile.TemporaryDirectory() as directory:
            for data, mime, expected in [(over_limit, 'image/gif', 413), (over_webp, 'image/webp', 413),
                                          (gif[:-3], 'image/gif', 422), (webp[:-4], 'image/webp', 422)]:
                path = Path(directory) / 'input'
                path.write_bytes(data)
                result = self.php(r'''
                    try { \ForBirds\ImageAnimation::frames(getenv('INPUT'),getenv('MIME')); echo '0'; }
                    catch (\ForBirds\ApiError $e) { echo json_encode($e->status); }
                ''', INPUT=str(path), MIME=mime)
                self.assertEqual(result, expected)

    def test_normalizes_exact_frame_timing_loop_and_removes_trailing_data(self):
        with tempfile.TemporaryDirectory() as directory:
            path = Path(directory) / 'output.webp'
            original = (ROOT / 'tests/fixtures/animated.webp').read_bytes()
            path.write_bytes(original + b'RIFF-trailing-encoder-data')
            result = self.php(r"""
                (new ReflectionMethod(\ForBirds\ImageAnimation::class,'normalizeWebp'))->invoke(null,getenv('INPUT'),[37,259],3);
                $data=file_get_contents(getenv('INPUT'));
                echo json_encode((new ReflectionMethod(\ForBirds\ImageAnimation::class,'webpTiming'))->invoke(null,$data));
            """, INPUT=str(path))
            self.assertEqual(result, {'delays': [37, 259], 'loop': 3})
            self.assertEqual(len(path.read_bytes()), len(original))

    def test_static_preview_alpha_and_legacy_white_background(self):
        with tempfile.TemporaryDirectory() as directory:
            result = self.php(r'''
                $source=getenv('DIR').'/alpha.png';
                $im=imagecreatetruecolor(32,16); imagealphablending($im,false); imagesavealpha($im,true);
                imagefill($im,0,0,imagecolorallocatealpha($im,0,0,0,127));
                imagefilledrectangle($im,8,4,24,12,imagecolorallocatealpha($im,255,0,0,0)); imagepng($im,$source);
                $p=new \ForBirds\ImagePreview(getenv('DIR'));
                $webp=$p->ensure($source,str_repeat('a',48),'image/png');
                $jpg=$p->ensure($source,str_repeat('a',48),'image/png','jpg');
                $w=imagecreatefromwebp($webp); $j=imagecreatefromjpeg($jpg);
                echo json_encode(['alpha'=>(imagecolorat($w,0,0)>>24)&127,
                    'white'=>imagecolorat($j,0,0)&0xffffff,'size'=>[imagesx($w),imagesy($w)],
                    'path'=>basename($webp),'legacy'=>basename($jpg)]);
            ''', DIR=directory)
            self.assertEqual(result['alpha'], 127)
            self.assertGreater(result['white'], 0xf0f0f0)
            self.assertEqual(result['size'], [32, 16])
            self.assertTrue(result['path'].endswith('.webp'))
            self.assertTrue(result['legacy'].endswith('.jpg'))

    def test_animation_roundtrip_timing_colors_loop_and_legacy(self):
        if not self.available():
            self.skipTest('PHP build lacks animated WebP mux/demux; CI requires it')
        for filename, mime in [('moving.gif', 'image/gif'), ('animated.webp', 'image/webp')]:
            with self.subTest(filename=filename), tempfile.TemporaryDirectory() as directory:
                source = ROOT / 'tests/fixtures' / filename
                before = source.read_bytes()
                result = self.php(r'''
                    $p=new \ForBirds\ImagePreview(getenv('DIR'));
                    $path=$p->ensure(getenv('SOURCE'),str_repeat('b',48),getenv('MIME'));
                    $jpg=$p->ensure(getenv('SOURCE'),str_repeat('b',48),getenv('MIME'),'jpg');
                    $im=new Imagick($path); $frames=[];
                    foreach($im as $frame) $frames[]=['size'=>[$frame->getImageWidth(),$frame->getImageHeight()],
                        'ms'=>$frame->getImageDelay()*1000/max(1,$frame->getImageTicksPerSecond()),
                        'color'=>$frame->getImagePixelColor(10,10)->getColor(),'loop'=>$frame->getImageIterations()];
                    $hashes=\ForBirds\MediaBans::hashes(getenv('SOURCE'),getenv('MIME'));
                    echo json_encode(['frames'=>$frames,'legacy'=>getimagesize($jpg)['mime'],
                        'hash'=>strlen($hashes['dhash']??'')]);
                ''', DIR=directory, SOURCE=str(source), MIME=mime)
                self.assertEqual(source.read_bytes(), before)
                frames = result['frames']
                self.assertEqual(len(frames), 2)
                self.assertEqual([f['size'] for f in frames], [[64, 32], [64, 32]])
                for actual, expected in zip([f['ms'] for f in frames], [70, 230]):
                    self.assertAlmostEqual(actual, expected, delta=10)
                self.assertGreater(frames[0]['color']['r'], frames[0]['color']['b'] + 150)
                self.assertGreater(frames[1]['color']['b'], frames[1]['color']['r'] + 150)
                self.assertEqual(frames[0]['loop'], 0)
                self.assertEqual(result['legacy'], 'image/jpeg')
                self.assertEqual(result['hash'], 64)

    def test_missing_animation_codec_is_explicit_and_leaves_no_partial_cache(self):
        if self.available():
            self.skipTest('covered on a GD-only or non-animation WebP build')
        with tempfile.TemporaryDirectory() as directory:
            result = self.php(r'''
                try { (new \ForBirds\ImagePreview(getenv('DIR')))->ensure('tests/fixtures/moving.gif',str_repeat('c',48),'image/gif'); echo 'null'; }
                catch (\ForBirds\ApiError $e) { echo json_encode([$e->status,$e->errorCode]); }
            ''', DIR=directory)
            self.assertEqual(result, [503, 'animation_processing_unavailable'])
            self.assertEqual(list(Path(directory).rglob('*.*')), [])
