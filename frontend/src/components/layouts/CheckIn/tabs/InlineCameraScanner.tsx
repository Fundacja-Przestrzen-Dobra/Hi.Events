import {useCallback, useEffect, useRef, useState} from "react";
import QrScanner from "qr-scanner";
import {t, Trans} from "@lingui/macro";
import {Button, Menu} from "@mantine/core";
import {IconBulb, IconBulbOff, IconCameraRotate} from "@tabler/icons-react";
import classes from "./InlineCameraScanner.module.scss";

interface Props {
    onAttendeeScanned: (attendeePublicId: string) => void;
}

type ScannerFailure =
    | "insecure"
    | "unavailable"
    | "blocked"
    | "denied"
    | "no-camera"
    | "in-use"
    | "unknown";

const RESCAN_AFTER_MS = 2500;

const classifyFailure = async (error: unknown): Promise<ScannerFailure> => {
    let permissionState: PermissionState | null = null;
    try {
        permissionState = (await navigator.permissions.query({name: "camera" as PermissionName})).state;
    } catch {
    }

    if (permissionState === "denied") return "blocked";

    let cause: unknown = error;
    if (typeof error === "string" && /camera not found/i.test(error)) {
        if (permissionState !== "granted") return "denied";
        try {
            const stream = await navigator.mediaDevices.getUserMedia({video: true});
            stream.getTracks().forEach((track) => track.stop());
            return "unknown";
        } catch (probeError) {
            cause = probeError;
        }
    }

    const name = (cause as {name?: string})?.name ?? "";

    if (name === "NotAllowedError" || name === "PermissionDeniedError") return "denied";
    if (name === "SecurityError") return "blocked";
    if (name === "NotFoundError" || name === "DevicesNotFoundError" || name === "OverconstrainedError") {
        return "no-camera";
    }
    if (name === "NotReadableError" || name === "TrackStartError" || name === "AbortError") {
        return "in-use";
    }
    return "unknown";
};

const failureMessage = (failure: ScannerFailure) => {
    switch (failure) {
        case "insecure":
            return t`The camera requires a secure HTTPS connection.`;
        case "unavailable":
            return t`This browser does not allow camera access.`;
        case "blocked":
            return t`The browser is blocking camera access for this page.`;
        case "denied":
            return t`Camera access was not granted.`;
        case "no-camera":
            return t`No camera was found on this device.`;
        case "in-use":
            return t`The camera is being used by another app.`;
        default:
            return t`Unable to start the camera.`;
    }
};

export const InlineCameraScanner = ({onAttendeeScanned}: Props) => {
    const videoRef = useRef<HTMLVideoElement>(null);
    const qrScannerRef = useRef<QrScanner | null>(null);
    const mountedRef = useRef(false);
    const onAttendeeScannedRef = useRef(onAttendeeScanned);
    const lastHandledRef = useRef<{code: string; timer: number} | null>(null);
    const [failure, setFailure] = useState<ScannerFailure | null>(null);
    const [isFlashAvailable, setIsFlashAvailable] = useState(false);
    const [isFlashOn, setIsFlashOn] = useState(false);
    const [cameraList, setCameraList] = useState<QrScanner.Camera[]>();

    useEffect(() => {
        onAttendeeScannedRef.current = onAttendeeScanned;
    }, [onAttendeeScanned]);

    const handleScanResult = useCallback((result: QrScanner.ScanResult) => {
        const code = result.data;
        const last = lastHandledRef.current;
        if (last?.code === code) {
            window.clearTimeout(last.timer);
            last.timer = window.setTimeout(() => {
                if (lastHandledRef.current?.code === code) lastHandledRef.current = null;
            }, RESCAN_AFTER_MS);
            return;
        }
        if (last) window.clearTimeout(last.timer);
        lastHandledRef.current = {
            code,
            timer: window.setTimeout(() => {
                if (lastHandledRef.current?.code === code) lastHandledRef.current = null;
            }, RESCAN_AFTER_MS),
        };
        onAttendeeScannedRef.current(code);
    }, []);

    const stopScanner = useCallback(() => {
        const scanner = qrScannerRef.current;
        if (!scanner) return;
        qrScannerRef.current = null;
        try {
            scanner.stop();
        } catch {
        }
        try {
            scanner.destroy();
        } catch {
        }
    }, []);

    const startScanner = useCallback(async () => {
        setFailure(null);
        if (!window.isSecureContext) {
            setFailure("insecure");
            return;
        }
        if (typeof navigator.mediaDevices?.getUserMedia !== "function") {
            setFailure("unavailable");
            return;
        }
        if (!videoRef.current) return;

        stopScanner();
        const scanner = new QrScanner(videoRef.current, handleScanResult, {
            maxScansPerSecond: 1,
            highlightScanRegion: false,
            highlightCodeOutline: false,
        });
        qrScannerRef.current = scanner;

        try {
            await scanner.start();
        } catch (error) {
            try {
                scanner.destroy();
            } catch {
            }
            if (qrScannerRef.current === scanner) qrScannerRef.current = null;
            if (!mountedRef.current) return;
            setFailure(await classifyFailure(error));
            return;
        }

        if (!mountedRef.current) {
            stopScanner();
            return;
        }

        try {
            setIsFlashAvailable(await scanner.hasFlash());
        } catch {
        }
        try {
            setCameraList(await QrScanner.listCameras(true));
        } catch {
        }
    }, [handleScanResult, stopScanner]);

    useEffect(() => {
        mountedRef.current = true;
        startScanner();
        return () => {
            mountedRef.current = false;
            const last = lastHandledRef.current;
            if (last) window.clearTimeout(last.timer);
            lastHandledRef.current = null;
            stopScanner();
        };
    }, [startScanner, stopScanner]);

    const handleFlashToggle = () => {
        if (!qrScannerRef.current || !isFlashAvailable) return;
        if (isFlashOn) {
            qrScannerRef.current.turnFlashOff();
        } else {
            qrScannerRef.current.turnFlashOn();
        }
        setIsFlashOn(!isFlashOn);
    };

    const handleCameraSelect = (camera: QrScanner.Camera) => {
        qrScannerRef.current?.setCamera(camera.id)
            .then(async () => {
                if (qrScannerRef.current) {
                    try {
                        const hasFlash = await qrScannerRef.current.hasFlash();
                        setIsFlashAvailable(hasFlash);
                    } catch {
                    }
                }
            })
            .catch(() => {
            });
    };

    return (
        <div className={classes.scanner}>
            <video ref={videoRef} className={classes.video} playsInline/>

            {failure ? (
                <div className={classes.failure} role="alert">
                    <p className={classes.failureMessage}>{failureMessage(failure)}</p>
                    <p className={classes.failureHint}>
                        <Trans>
                            Allow camera access in your browser's site settings, then reload the page. If the link opened inside an app (e.g. Telegram or Messenger), open it in Chrome or Safari instead.
                        </Trans>
                    </p>
                    <Button variant="white" color="dark" size="compact-sm" radius="xl" onClick={startScanner}>
                        {t`Try again`}
                    </Button>
                </div>
            ) : (
                <>
                    <div className={classes.reticle}>
                        <span className={`${classes.corner} ${classes.tl}`}/>
                        <span className={`${classes.corner} ${classes.tr}`}/>
                        <span className={`${classes.corner} ${classes.bl}`}/>
                        <span className={`${classes.corner} ${classes.br}`}/>
                    </div>

                    <div className={classes.controls}>
                        {isFlashAvailable && (
                            <Button
                                onClick={handleFlashToggle}
                                variant="default"
                                size="compact-sm"
                                radius="xl"
                                className={classes.control}
                                leftSection={isFlashOn ? <IconBulb size={14}/> : <IconBulbOff size={14}/>}
                            >
                                {isFlashOn ? t`Flash on` : t`Flash off`}
                            </Button>
                        )}
                        {cameraList && cameraList.length > 1 && (
                            <Menu shadow="md" width={220}>
                                <Menu.Target>
                                    <Button
                                        variant="default"
                                        size="compact-sm"
                                        radius="xl"
                                        className={classes.control}
                                        leftSection={<IconCameraRotate size={14}/>}
                                    >
                                        {t`Camera`}
                                    </Button>
                                </Menu.Target>
                                <Menu.Dropdown>
                                    <Menu.Label>{t`Select camera`}</Menu.Label>
                                    {cameraList.map((camera, index) => (
                                        <Menu.Item key={index} onClick={() => handleCameraSelect(camera)}>
                                            {camera.label}
                                        </Menu.Item>
                                    ))}
                                </Menu.Dropdown>
                            </Menu>
                        )}
                    </div>
                </>
            )}
        </div>
    );
};
