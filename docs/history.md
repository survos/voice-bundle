> **History.** This is the design note and first live run from when speech lived in media-bundle
> (`Survos\MediaBundle\Speech`, never released). It moved into this bundle because media-bundle
> can't be installed in ZM (its `media` table collides with Omeka's). Names changed on the way:
> `SpeechRequest` became `VoiceSpec` plus the text, `SpeechClip` became `VoiceClip`, `SpeechGenerator`
> became `VoiceLibrary`, and `FfprobeDurationProbe` became `FfmpegAudioProbe`. The ZM-compatible
> 16-character key is now an app-supplied `VoiceKeyInterface`. See the README for the current API.

# Speech clips as generated assets

Text-to-speech keeps turning up: podcast-studio episodes, ZM tour movies (`story:voice`), otio-demo
narration, rph rehearsal. Each app hand-rolls the same steps: synthesize, store, probe, record the URL.
This note says where that belongs in media-bundle and describes the minimal version in `src/Speech/`.

## How generated assets work here today

The short answer: **media-bundle doesn't generate assets. mediary does.**

- **Request.** An app registers a `Media` row (`MediaRegistry::ensureMedia($url)`). The id is
  `xxh3(url)` (`MediaIdentity`). Persisting it in place `new` makes workflow-extras queue the
  `dispatch` transition (`MediaWorkflowDefinition`, `media.dispatch` transport).
- **Dispatch.** An app listener sends the URL to mediary (`MediaBatchDispatcher`, `POST /{client}/batch`).
- **Storage.** Mediary archives the original to *its* S3 bucket (`orig/aa/bb/<hex>.<ext>`) and runs
  imgproxy/imagor, OCR and AI. The bundle has `league/flysystem` in `require` but nothing in `src/`
  used it before this change.
- **Recording.** Mediary posts a signed `asset.analyzed` webhook (or the app polls with `probe()`).
  `MediaUpdateApplier` writes `s3Url`, dimensions and `status` onto the row, then fires
  `MediaUpdatedEvent`.
- **Serving.** Thumbnails are not stored at all. `MediaUrlGenerator::resize()` builds a
  `{host}/media/{preset}/{id}` URL, and mediary/imgproxy renders it on request. The URL is a
  function of the source, so nothing has to be recorded.

## Does a TTS clip fit as another derivative kind?

**Not as a mediary derivative. It does fit as a content-addressed asset that the app generates.**

What carries over from thumbnails: the asset is identified by a hash of its inputs, the same
request always gives the same URL, it is written once and read many times, and a public URL comes back.

What doesn't carry over:

1. **There is no source asset.** A thumbnail is derived from a `Media` row that already exists.
   A clip is derived from text, voice, model and instructions. Its owner is a scene, a script
   line or an episode, not a media row.
2. **It can't be produced on request at a URL.** Synthesis is slow, sometimes paid, and limited
   by the GPU (VoiceStudio has one worker and returns 429 beyond one queued request). So a clip
   has to be generated ahead of time, not rendered at a `/media/{preset}/{id}`-style URL.
3. **Mediary can't reach the voice.** VoiceStudio runs on `127.0.0.1:3900` on the laptop, and
   mediary runs on fsn1. The app that owns the platform has to call it.

So generation belongs on the app side, in the same shape as `SidecarClient::remember()`: the key
is computed locally, and the costly step runs only when the key is missing. The `README` rule
"Perform OCR, tagging … belong to mediary" was about work that mediary can do for every app. TTS
is work that only the app can do.

## What's built (`src/Speech/`)

```
SpeechRequest          text, voice, model, ?instructions, format=mp3, options[]   → key(), invokeOptions()
SpeechClip             key, path, url, mimeType, bytes, seconds, voice, model, generated → toVoiceMeta()
SpeechGenerator        find() / generate() / url() / path()
GenerateSpeechMessage  request + ownerType, ownerId, context
GenerateSpeechHandler  #[AsMessageHandler] → generate() → SpeechGeneratedEvent; 429 → RecoverableMessageHandlingException(retry-after)
SpeechGeneratedEvent   clip + message (owner ref comes back to the app's listener)
AudioDurationProbeInterface / FfprobeDurationProbe
```

- **Identity.** `key()` is the first 16 hex characters of the sha256 of
  `text \0 voice \0 model \0 instructions`. For mp3 with no extra options, that is exactly ZM
  `StoryVoice`'s hash. Format and options such as `speed` are appended only when they are not the
  default, because they change the audio. The text is hashed exactly as given, so the caller
  normalizes it first.
- **Layout.** `{prefix}/{key[0..1]}/{key}.mp3`, with `{key}.json` next to it holding the mime
  type, byte count, seconds, voice and model. A reused clip costs one small read and no ffprobe
  run. Audio found without a sidecar is probed once, and the sidecar is written then.
- **Synthesis.** `$platform->invoke($model, $text, ['voice', 'response_format', 'instructions', …])->getResult()`
  must be a `BinaryResult`, or it throws instead of storing a chat reply as an mp3. The mime type
  comes from the response's Content-Type (from the Generic bridge's `TextToSpeech\ResultConverter`)
  and falls back to the format's mime type.
- **Storage write.** `ContentType`/`mimetype` (`audio/mpeg`) are set, plus `visibility` if configured.

### Config

```yaml
survos_media:
    speech:
        platform: ai.platform.voicestudio   # any PlatformInterface with a TTS model
        storage: speech.storage             # Flysystem operator (S3)
        public_url: '%env(S3_ENDPOINT)%/%env(SPEECH_S3_BUCKET)%'   # INCLUDING the storage's own prefix, if it has one
        prefix: speech                      # default
        ffprobe: ffprobe                    # null to skip duration
        visibility: ~                       # or 'public' if the bucket has no public-read policy

framework:
    messenger:
        transports:
            speech: 'doctrine://default?queue_name=speech'   # ONE consumer for a single-GPU VoiceStudio
        routing:
            Survos\MediaBundle\Speech\GenerateSpeechMessage: speech
```

Setting any key under `speech` turns the feature on (`canBeEnabled`). `platform`, `storage` and
`public_url` are required, and the bundle fails at container build if they are missing or if
`symfony/ai-platform` isn't installed. It doesn't depend on a particular bridge. The VoiceStudio
platform is the one podcast-studio already builds:
`Generic\Factory::createPlatform($url, $key, $http, new ModelCatalog([$model => ['class' => TextToSpeechModel::class, …]]), supportsTextToSpeech: true)`,
which needs `symfony/ai-generic-platform: dev-generic-tts as 1.0.0-BETA2` from the
`tacman/ai-generic-platform` fork until symfony/ai#3058 is released. For OpenAI,
`ai.platform.openai` with `gpt-4o-mini-tts` works as it is.

### How an app uses it

**Sync** (CLI, a few clips, or a caller that needs seconds immediately, like a timeline layout):

```php
$clip = $speech->generate(new SpeechRequest($text, 'coral', 'gpt-4o-mini-tts', $instructions));
$scene['meta']['voice'] = $clip->toVoiceMeta();   // {src, seconds, voice, model}
```

**Async** (web requests, many lines, a GPU shared with other apps):

```php
$bus->dispatch(new GenerateSpeechMessage($request, ownerType: 'scene', ownerId: $block['id'], context: ['story' => $id]));

#[AsEventListener]
public function onSpeech(SpeechGeneratedEvent $e): void { /* write $e->clip->toVoiceMeta() onto the owner */ }
```

**Status without a table.** `$speech->find($request)` returns the clip or `null` and never
synthesizes. `$speech->url($request)` gives the URL the clip will have before it exists. So a
page can render a player whose `src` is known in advance and poll `find()`, or use a
Mercure/Turbo push from the event listener, without the bundle keeping a status row.

## First live run: ZM's Des Moines guide on VoiceStudio (2026-11-23)

The story was `zm:old-downtown-des-moines-guide`: 18 narrated segments, using the voices
`expr-voice-2-f` and `expr-voice-3-m` with the `kittentts` model.

- **Wiring.** The generator was wired to ZM's `app.platform.voicestudio` (Generic bridge from the
  `tacman/ai-generic-platform` fork, branch `generic-tts`) and to ZM's `narration.storage` (Hetzner
  S3, bucket `museado`, storage prefix `narration`, generator prefix `speech`). Clips landed under
  `museado/narration/speech/{aa}/{key}.mp3`.
- **Async run.** 18 `GenerateSpeechMessage`s went to a doctrine `speech` transport, drained by one
  consumer.
  - Wall time: 172 s for 554.6 s of audio, about 3.3× realtime.
  - The first clip arrived after 15 s, then roughly 2–28 s per clip depending on length.
  - No 429s and no retries.
- **Checks.**
  - Every clip returns HTTP 200 with `audio/mpeg` and an ID3 mp3 body.
  - The sidecars are served as `application/json`.
  - Every probed duration matches ZM's own `meta.voice.seconds` to within 0.02 s, except one walk
    segment (3.94 s vs 3.77 s), because KittenTTS is not deterministic.
- **Key compatibility.** All 18 keys equal the hashes in ZM's existing file names
  (`stop-1-look-4a4a0b63ee7dedf9.mp3` → `speech/4a/4a4a0b63ee7dedf9.mp3`).
- **Reuse.** Re-dispatching a segment took 1.1 s end to end and reported `generated: false`. The
  object's ETag and Last-Modified were unchanged, and VoiceStudio wasn't called.

What it showed about the design:

1. **The bundle can't be installed where it's needed.** ZM is an Omeka port, and its Omeka `Media`
   entity already owns a `media` table. media-bundle maps `BaseMedia` onto `media` unconditionally
   (kit `HasDoctrineEntities`) and `#[RequiredBundle]`s workflow-messenger. So just to get TTS, an
   app takes on a table collision (the next `make:migration` would ALTER Omeka's table), an
   API Platform `/media` resource and a mediary client.
   - For this reason the live run used a kernel subclass that registers exactly what
     `survos_media.speech` would register, inside ZM's own kernel with a separate cache dir,
     rather than `composer require` plus `link`.
   - `src/Speech` depends on none of the rest of the bundle, so open question 2 is now answered:
     **move it to its own package** (for example `survos/speech-bundle`, kit-based, no entities).
2. **`public_url` has to include the Flysystem storage's own prefix.** The generator only knows
   paths relative to the storage, so the bucket URL alone gives 404s. The config comment now says so.
3. **A storage-level `visibility: public` is enough.** ZM's `narration.storage` sets it, and the
   bundle's `visibility` option wasn't needed. Content-Type came through from the write config.
4. **Moving an app over costs a re-synthesis.** The keys match ZM's, but the paths don't, so the
   first run re-spoke every clip (3 minutes of GPU) even though identical-key audio was already
   there. A one-time copy (`stop-x-{key}.mp3` → `speech/{aa}/{key}.mp3` plus a probed sidecar)
   would avoid that. It isn't worth bundle code.
5. **Throughput.** One consumer keeps VoiceStudio's single worker busy without 429s. ZM's own
   `StoryVoice` pipelines two requests (one speaking, one queued). The Messenger equivalent is two
   consumers on the `speech` transport, and the handler already turns the 429 that a third would
   get into a delayed retry.

## Open questions

1. **Should clips be `Audio` media rows?** Right now nothing is persisted: the S3 object plus its
   sidecar is the record, and the app keeps the URL on its own entity, as ZM does. Registering
   `ensureMedia($clip->url, Audio::class)` would put clips in `/api/media` and send them to
   mediary, but mediary is built around images and would `dispatch` them for nothing. `Audio::$duration`
   is also an int, while clips need fractional seconds. My suggestion is to leave them out until
   an app needs to search clips.
2. **Where does it live?** *(Answered by the live run: its own package. See finding 1 above.)* media-bundle is going to be renamed `mediary-bundle` (a mediary
   client), and speech doesn't involve mediary. `src/Speech/` has no dependency on the rest of the
   bundle and would move cleanly into a small `survos/speech-bundle`. It's in media-bundle for now
   because that's where "generated asset" was asked for, and because the bundle already requires
   flysystem.
3. **Locking.** Two workers given the same request both synthesize and both write identical bytes.
   With one consumer on the `speech` transport this can't happen. If apps share a VoiceStudio
   across processes, a `symfony/lock` keyed by the clip key in `generate()` would stop the wasted
   GPU time.
4. **Retry policy.** A 429 is retried after Retry-After (default 5 s) with `forceRetry: false`, so
   the transport's `max_retries` still limits it. Long scripts may want a larger `max_retries` on
   the `speech` transport.
5. **ZM migration.** The hashes match, but ZM's paths are `narration/{story}/{block}-{hash}.mp3`
   and the new layout is `speech/{aa}/{hash}.mp3`. Moving ZM over means one-time copies or
   re-voicing. Either is cheap, but it's a choice for ZM to make.
6. **Long text.** OpenAI caps input at 4096 characters. Chunking and concatenating (ffmpeg concat)
   is out of scope here, and callers send one scene or line per request.
7. **Streaming.** The Generic bridge rejects `stream_format`, so clips are whole-file only.

Tests: `tests/Speech/` covers key stability and the ZM hash match, generate/reuse/find, probing
audio that has no sidecar, rejecting a non-audio result, the handler event, 429 → recoverable
retry, and a real ffprobe run on a generated 24 kHz mono mp3.
