import { Paperclip, X } from 'lucide-react';
import { type ClipboardEvent, type DragEvent, useEffect, useMemo, useRef, useState } from 'react';
import { type FileRules, lighter, type Sent, base } from './api';
import { bytes, useWords } from './words';

const accepts: Record<FileRules['kinds'][number], string> = {
    picture: 'image/png,image/jpeg,image/webp,image/gif',
    text: '.txt,.log,.md,.csv,.json,.yml,.yaml,.toml,.ini,.cfg,.conf,.properties,text/plain',
    archive: '.zip,.gz',
    pdf: '.pdf',
};

/** The files of a message that is being written. */
export function useFiles(rules: FileRules | undefined) {
    const { t, locale } = useWords();
    const [files, setFiles] = useState<File[]>([]);
    const [wrong, setWrong] = useState('');
    const [over, setOver] = useState(false);
    const add = async (more: File[]) => {
        if (!rules?.on || more.length === 0) return;
        setWrong('');
        const light = await Promise.all(more.map(lighter));
        const big = light.find((file) => file.size > rules.max_mb * 1024 * 1024);
        if (big) setWrong(t('why.file_big', { file: big.name, size: rules.max_mb }));
        const fit = light.filter((file) => file.size <= rules.max_mb * 1024 * 1024);
        setFiles((now) => {
            if (now.length + fit.length > rules.max_count) setWrong(t('why.files_count', { count: rules.max_count }));
            return [...now, ...fit].slice(0, rules.max_count);
        });
    };
    return {
        files,
        wrong,
        setWrong,
        add,
        /** Files taken back from a message that was not sent. */
        put: setFiles,
        /** Something is held over the box and can be dropped. */
        over,
        remove: (at: number) => {
            setWrong('');
            setFiles((now) => now.filter((_, n) => n !== at));
        },
        clear: () => {
            setWrong('');
            setFiles([]);
        },
        help: rules ? `${t('files_help', { count: rules.max_count, size: bytes(rules.max_mb * 1024 * 1024, locale) })} ${t('files_plain')}` : '',
        /** For the box around the text: dropping and pasting work anywhere in it. */
        catches: {
            onDragOver: (event: DragEvent) => {
                if (!rules?.on || !event.dataTransfer.types.includes('Files')) return;
                event.preventDefault();
                setOver(true);
            },
            onDragLeave: (event: DragEvent) => {
                if (!event.currentTarget.contains(event.relatedTarget as Node | null)) setOver(false);
            },
            onDrop: (event: DragEvent) => {
                setOver(false);
                if (!rules?.on || !event.dataTransfer.files.length) return;
                event.preventDefault();
                void add([...event.dataTransfer.files]);
            },
            onPaste: (event: ClipboardEvent) => {
                const pasted = [...event.clipboardData.files];
                if (!rules?.on || !pasted.length) return;
                event.preventDefault();
                void add(pasted);
            },
        },
    };
}
export type Files = ReturnType<typeof useFiles>;

export function Attach({ files, rules, text }: { files: Files; rules: FileRules; text?: string }) {
    const { t } = useWords();
    const field = useRef<HTMLInputElement>(null);
    if (!rules.on || rules.kinds.length === 0) return null;
    return (
        <>
            <button type='button' className='supp-quiet-button supp-attach' title={files.help} onClick={() => field.current?.click()} disabled={files.files.length >= rules.max_count}>
                <Paperclip aria-hidden size={18} />
                {text ?? t('attach')}
            </button>
            <input
                ref={field}
                type='file'
                multiple
                hidden
                aria-label={t('attach')}
                accept={rules.kinds.map((kind) => accepts[kind]).join(',')}
                onChange={(event) => {
                    void files.add([...(event.currentTarget.files ?? [])]);
                    event.currentTarget.value = '';
                }}
            />
        </>
    );
}

export function Chosen({ files }: { files: Files }) {
    const { t, locale } = useWords();
    return (
        <>
            {files.files.length > 0 && (
                <ul className='supp-chosen'>
                    {files.files.map((file, at) => (
                        <li key={`${file.name}-${file.size}-${file.lastModified}-${at}`}>
                            <Small file={file} />
                            <bdi className='supp-chosen-name'>{file.name}</bdi>
                            <span className='supp-soft'>{bytes(file.size, locale)}</span>
                            <button type='button' className='supp-icon-button' aria-label={t('remove_file', { file: file.name })} onClick={() => files.remove(at)}>
                                <X aria-hidden size={16} />
                            </button>
                        </li>
                    ))}
                </ul>
            )}
            {files.wrong && (
                <p role='alert' className='supp-help supp-wrong'>
                    {files.wrong}
                </p>
            )}
        </>
    );
}

function Small({ file }: { file: File }) {
    const url = useMemo(() => (/^image\/(png|jpeg|webp|gif)$/.test(file.type) ? URL.createObjectURL(file) : null), [file]);
    useEffect(() => () => void (url && URL.revokeObjectURL(url)), [url]);
    return url ? <img src={url} alt='' className='supp-small' /> : null;
}

/** The files of a message that arrived. Pictures can be looked at, everything else can only be downloaded. */
export function Arrived({ files }: { files: Sent[] }) {
    const { t, locale } = useWords();
    const pictures = files.filter((file) => file.kind === 'picture');
    const others = files.filter((file) => file.kind !== 'picture');
    return (
        <>
            {pictures.length > 0 && (
                <div className='supp-pictures'>
                    {pictures.map((file) => (
                        <a key={file.id} href={`${base}/files/${file.id}`} target='_blank' rel='noopener' aria-label={t('open_picture', { file: file.name })}>
                            <img src={`${base}/files/${file.id}`} alt={file.name} width={file.width ?? undefined} height={file.height ?? undefined} loading='lazy' />
                        </a>
                    ))}
                </div>
            )}
            {others.length > 0 && (
                <ul className='supp-files'>
                    {others.map((file) => (
                        <li key={file.id}>
                            <a href={`${base}/files/${file.id}?download=1`} download={file.name}>
                                <Paperclip aria-hidden size={16} />
                                <bdi>{file.name}</bdi>
                                <span className='supp-soft'>{bytes(file.size, locale)}</span>
                            </a>
                        </li>
                    ))}
                </ul>
            )}
        </>
    );
}
