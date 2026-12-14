# survos/voice-bundle

Text to speech as stored clips. You ask for a line in a voice and get back a public URL, its length,
and where the speech starts and ends inside it. The bundle synthesises the line once, stores it on S3
(or any Flysystem storage), and reuses it on every later request for the same line in the same voice.

- **One service.** `VoiceLibrary` covers synthesis, storage, URLs, existence checks and timing.
- **Named engines.** A local VoiceStudio (or any OpenAI-compatible `/v1/audio/speech` server), any
  Symfony AI platform (OpenAI), or macOS `say`. Each voice picks its engine and model.
- **A queue.** `request()` returns the URL at once and generates in the background.
  `VoiceGeneratedEvent` tells your app when the clip is stored.
- **No database tables.** A small JSON file beside each clip is the record. Your app keeps the URL on
  its own rows.

## Install

```bash
composer require survos/voice-bundle
```

The `openai_compatible` engine (VoiceStudio) needs text to speech in Symfony AI's Generic bridge.
That is [symfony/ai#3058](https://github.com/symfony/ai/pull/3058); until it is released, use the fork:

```json
"repositories": [{"type": "vcs", "url": "https://github.com/tacman/ai-generic-platform"}],
"require": {
    "symfony/ai-generic-platform": "dev-generic-tts as 1.0.0-BETA2",
    "symfony/ai-platform": "dev-main as 1.0.0-BETA2"
}
```

(This is how rph requires it; match the alias to the ai-platform version you use.)

`voice:engines` says when the bridge is missing. The other engines don't need it.

## Configure

```yaml
# config/packages/survos_voice.yaml
survos_voice:
    storage: voices.storage                    # a Flysystem operator (flysystem-bundle storage id)
    public_url: '%env(VOICES_PUBLIC_URL)%'     # storage root URL, INCLUDING the storage's own prefix
    engines:
        voicestudio:
            type: openai_compatible
            base_url: '%env(VOICESTUDIO_URL)%' # http://127.0.0.1:3900
        openai:
            type: platform
            platform: ai.platform.openai
            default_model: gpt-4o-mini-tts
        say:
            type: macos_say
```

```yaml
# config/packages/flysystem.yaml: public objects, path-style S3 (Hetzner)
flysystem:
    storages:
        voices.storage:
            adapter: aws
            visibility: public
            options:
                client: app.s3_client
                bucket: museado
                prefix: rph/voices
```

With that storage, `public_url` is `https://fsn1.your-objectstorage.com/museado/rph/voices`. The
bucket URL without `rph/voices` gives 404s.

Players that analyse audio in Web Audio (lip sync) need `crossOrigin = 'anonymous'` on the element,
and the bucket must send CORS headers for GET.

Other settings:

| setting | default | |
|---|---|---|
| `prefix` | `''` | Folder inside the storage, when the storage is shared with other files |
| `key` | `null` | Service id of a `VoiceKeyInterface`; see [Keys](#keys) |
| `visibility` | `null` | Flysystem visibility for each write, if the storage does not set it |
| `ffprobe`, `ffmpeg` | binary names | `ffprobe: null` skips measuring |
| `speech_range` | `true` | Record `speechStart` and `speechDuration` (silencedetect) |
| `cache`, `index_ttl` | `cache.app`, 600 | The cached storage listing `has()` answers from |
| `queue.transport` | `voice` | Transport the bundle adds and routes to; `false` to route it yourself |
| `queue.dsn` | `doctrine://default?queue_name=voice` | |

Engine settings: `base_url`, `api_key`, `timeout` (300 s), `health` (`/health`, or null),
`speech_path`, `platform`, `default_model`, `rate` (say, words per minute).

## Use

```php
use Survos\VoiceBundle\Model\VoiceSpec;
use Survos\VoiceBundle\VoiceLibrary;

$voice = new VoiceSpec(engine: 'voicestudio', voice: 'expr-voice-3-m', model: 'kittentts');

$clip = $library->generate($voice, 'Walk north on Fourth Street.');   // waits; reuses a stored clip
$clip->url;             // https://…/bf/bf689d22….mp3
$clip->seconds;         // 3.31
$clip->speechStart;     // 0.06: the engine's leading silence
$clip->speechDuration;  // 3.25
$clip->generated;       // false when it was already stored

$url = $library->request($voice, $text, 'scene', (string) $scene->id);  // queued; URL now, audio soon
$library->url($voice, $text);    // where it is or will be, no I/O
$library->has($voice, $text);    // from a cached listing: a page of 800 lines makes no HEAD requests
$library->find($voice, $text);   // the stored clip or null, never synthesises
$library->findUrl($url);         // a clip from any URL resolve() accepts
$library->derive($clip, 'fast', ['-af', 'atempo=1.25']);   // {key}-fast.mp3 beside it
```

`VoiceSpec` holds `engine`, `voice`, `model`, `instructions`, `speed`, `seed`, `format` (mp3, wav,
opus, aac, flac) and `options` (anything else the server takes, such as `num_step`). Everything in
it is part of the key. Normalise the text (strip tags, trim) before you pass it.

### Queue

`GenerateVoiceMessage` goes to the `voice` transport. Run one consumer per engine that has a single
worker: VoiceStudio answers 429 when more than one request is waiting.

```bash
bin/console messenger:consume voice
```

A 429 that still gets through is retried after the server's `Retry-After` (5 s by default), up to
the transport's `max_retries`. Listen for `VoiceGeneratedEvent` to record the result:

```php
#[AsEventListener]
public function onVoice(VoiceGeneratedEvent $event): void
{
    $scene = $this->scenes->find($event->message->ownerId);
    $scene->voice = $event->clip->toVoiceMeta();   // {src, seconds, voice, model}
}
```

### Commands

```bash
bin/console voice:engines                                       # which engines can synthesise here
bin/console voice:say "Hello." --engine=voicestudio --voice=expr-voice-2-f --model=kittentts
bin/console voice:say "Hello." --engine=say --voice=Samantha --async
bin/console voice:upload take.mp3 <key> [--variant=fx]          # audio made elsewhere
bin/console voice:adopt narration/old-downtown --dry-run        # copy old clips into the layout
bin/console voice:index:clear
```

## Storage layout

```
[{prefix}/]{aa}/{key}.mp3         the clip ({aa} = first two characters of the key)
[{prefix}/]{aa}/{key}.json        v, key, mimeType, bytes, seconds, speechStart, speechDuration,
                                  engine, voice, model, createdAt
[{prefix}/]{aa}/{key}.wav         another format of the same line, when the key leaves the format out
[{prefix}/]{aa}/{key}.wav.json    its sidecar: only an mp3's sidecar is plain {key}.json
[{prefix}/]{aa}/{key}-{variant}.mp3   derived audio (fx, a retimed take), with its own .json
```

The audio file decides whether a clip exists. A sidecar whose audio is gone is ignored, and
`generate()` makes the clip again. A clip found without its sidecar (uploaded by hand, adopted)
is measured once and gets one.

## Keys

The default key is sha256 of the voice's settings and the text (`DefaultVoiceKey`, 64 hex
characters). Unset settings are left out, so adding `seed` later does not change the keys of clips
that never used it.

An app that already has stored clips keeps its own recipe, so moving to the bundle re-synthesises
nothing:

```php
final class StoryVoiceKey implements VoiceKeyInterface   // ZM's 16-character recipe
{
    public function key(VoiceSpec $spec, string $text): string
    {
        return substr(hash('sha256', implode("\0", [$text, $spec->voice, (string) $spec->model, (string) $spec->instructions])), 0, 16);
    }
}
```

```yaml
survos_voice:
    key: App\Voice\StoryVoiceKey
```

A key is 16 to 64 lowercase hex characters.

## Old URLs

Apps often have committed data full of the URLs they used before. Implement
`LegacyUrlResolverInterface` (autoconfigured) to map them to storage paths. `resolve()` and
`findUrl()` then accept them, and a controller can redirect:

```php
final class OldVoicePaths implements LegacyUrlResolverInterface
{
    public function resolve(string $url): ?string
    {
        return preg_match('#^/media/voices/([0-9a-f]{64})\.mp3$#', $url, $m) ? substr($m[1], 0, 2).'/'.$m[1].'.mp3' : null;
    }
}
```

## Your own engine

Implement `EngineInterface` (`name()`, `unavailableReason()`, `synthesize()`); it is autoconfigured,
and `VoiceSpec::$engine` selects it by name.

## Not here (yet)

- **Transcription.** Speech to text produces text, not a stored clip, so it stays a task in
  ai-workflow-bundle (`transcribe_audio_local`). It can share this bundle's VoiceStudio engine once
  the Generic bridge does speech to text.
- **Locking across apps.** Two apps sharing one VoiceStudio rely on the 429 retry. A shared
  semaphore per engine is the next step if that becomes a bottleneck.

[docs/history.md](docs/history.md) has the original design note and the first live run (ZM's Des
Moines guide: 18 clips, 554.6 s of audio in 172 s, all keys matching ZM's files).
