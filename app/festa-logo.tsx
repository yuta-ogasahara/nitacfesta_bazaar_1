import Image from "next/image";

/** 高専祭（NITAC FESTA 2026）のロゴ。背景は透明なので、ページ背景（ロゴと同じ #FBEC9D）になじむ */
export default function FestaLogo() {
  return (
    <div className="festa-logo">
      <Image
        src="/nitacfesta-logo.png"
        alt="NOVA NITAC FESTA 2026"
        width={1054}
        height={498}
        priority
        sizes="(max-width: 560px) calc(100vw - 32px), 528px"
      />
    </div>
  );
}
